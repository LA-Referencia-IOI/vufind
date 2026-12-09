<?php

namespace VuFindSearch\Backend\HybridSearch;

use VuFindSearch\Backend\Exception\BackendException;
use VuFindSearch\Backend\Solr\Backend as SolrBackend;
use VuFindSearch\ParamBag;
use VuFind\Service\SemanticSearch\BrowserQueryVector;
use VuFind\Service\SemanticSearch\EmbeddingService;
use VuFind\Service\SemanticSearch\QueryVectorProviderInterface;
use VuFindSearch\Query\AbstractQuery;
use VuFindSearch\Query\Query;

use function explode;
use function implode;
use function in_array;
use function json_encode;
use function microtime;
use function sprintf;

/**
 * SOLR Hybrid search backend with RRF.
 *
 * @category VuFind
 * @package  Search
 * @author   Jesiel Viana <jesielviana@proton.me>
 */
class Backend extends SolrBackend
{
    /**
     * Embedding Service.
     *
     * @var QueryVectorProviderInterface
     */
    protected $embeddingService;

    /**
     * Vector field name.
     *
     * @var string
     */
    protected $vectorField;

    /**
     * Minimum score for vector search.
     *
     * @var float
     */
    protected $minScore;

    /**
     * RRF K parameter.
     *
     * @var int
     */
    protected $rrfK;

    /**
     * Top K for vector search in hybrid mode.
     *
     * @var int
     */
    protected $topK;

    /**
     * Whether vector field is multivalued/nested.
     *
     * @var bool
     */
    protected $vectorMultivalued;

    /** @var bool Whether highlighting is enabled for this backend. */
    protected $highlightEnabled;

    /** @var string Vector query parser. */
    protected $queryParser;

    /**
     * Constructor.
     *
     * @param \VuFindSearch\Backend\Solr\Connector $connector        SOLR connector
     * @param QueryVectorProviderInterface                     $embeddingService Embedding Service
     * @param string                               $vectorFld        Vector field name
     * @param float                                $minScore         Minimum score
     * @param int                                  $rrfK             RRF K parameter
     * @param int                                  $topK             Top K for hybrid
     * @param bool                                 $vectorMultivalued Whether vector field is multivalued
     * @param bool                                 $highlightEnabled Whether highlighting is enabled
     * @param string                               $queryParser Vector query parser
     * @param ?float                               $minTraverse Minimum similarity for graph traversal
     * @param bool                                 $earlyTermination Enable knn earlyTermination
     * @param ?float                               $efSearchScaleFactor knn efSearchScaleFactor
     */
    public function __construct(
        $connector,
        QueryVectorProviderInterface $embeddingService,
        $vectorFld,
        $minScore,
        $rrfK,
        $topK,
        $vectorMultivalued = true,
        $highlightEnabled = true,
        $queryParser = 'knn',
        protected ?float $minTraverse = null,
        protected bool $earlyTermination = true,
        protected ?float $efSearchScaleFactor = null
    ) {
        parent::__construct($connector);
        $this->embeddingService = $embeddingService;
        $this->vectorField = $vectorFld;
        $this->minScore = $minScore;
        $this->rrfK = $rrfK;
        $this->topK = $topK;
        $this->vectorMultivalued = (bool) $vectorMultivalued;
        $this->highlightEnabled = (bool) $highlightEnabled;
        $this->queryParser = $queryParser;
    }

    /**
     * Perform a search and return a raw response.
     *
     * @param AbstractQuery $query  Search query
     * @param int           $offset Search offset
     * @param int           $limit  Search limit
     * @param ParamBag      $params Search backend parameters
     *
     * @return string
     */
    public function rawJsonSearch(
        AbstractQuery $query,
        $offset,
        $limit,
        ?ParamBag $params = null
    ) {
        $params = $params ?: new ParamBag();
        if (!$this->highlightEnabled) {
            $params->set('hl', 'false');
        }

        // 1. OTIMIZAÇÃO: Curto-circuito para requisições de contagem/spellcheck (rows=0)
        if ($limit === 0) {
            return parent::rawJsonSearch($query, $offset, $limit, $params);
        }

        $this->injectResponseWriter($params);

        $lookFor = '';
        if ($query instanceof Query) {
            $lookFor = $query->getString();
        }

        if (EmbeddingService::normalizeText($lookFor) === '') {
            if ($query instanceof Query && $lookFor !== '') {
                $query = clone $query;
                $query->setString('');
            }
            return parent::rawJsonSearch($query, $offset, $limit, $params);
        }

        // 2. Gerar Embedding apenas para a consulta válida de resultados
        $embeddingArray = $this->embeddingService->embed($lookFor);

        if (!$embeddingArray) {
            throw new BackendException('Problem connecting to Embedding API.');
        }

        // Build lexical parameters to get correct q/filters
        $lexicalParams = $this->getQueryBuilder()->build($query, $params);
        $lexicalQ = $lexicalParams->get('q')[0] ?? '*:*';
        $lexicalParser = $lexicalParams->get('defType')[0] ?? $lexicalParams->get('qt')[0] ?? 'lucene';

        // Merge lexical parameters into main params
        $params->mergeWith($lexicalParams);
        $params->remove('q');
        $params->remove('defType');
        $params->remove('qt');
        $params->remove('rows');
        $params->remove('start');

        // 3. OTIMIZAÇÃO DE CAMPOS (fl): Evita o uso de 'fl=*' se possível
        $fl = $params->get('fl');
        if ($fl) {
            $flArray = explode(',', implode(',', (array) $fl));
            if (!in_array('score', $flArray, true)) {
                $params->add('fl', 'score');
            }
        } else {
            $params->set('fl', '*,score');
        }
        $finalFl = implode(',', (array) $params->get('fl'));

        // Construct Combined Query DSL
        $allParents = '*:* -_nest_path_:*';
        $vectorString = '[' . implode(',', $embeddingArray) . ']';

        $vectorQuery = $this->buildVectorQueryNode($vectorString, $allParents);
        $combinedQuery = [
            'queries' => [
                'lexical' => [
                    $lexicalParser => [
                        'query' => $lexicalQ,
                    ],
                ],
                'vector' => $vectorQuery,
            ],
            'limit' => $limit,
            'offset' => $offset,
            'fields' => $finalFl,
            'params' => [
                'combiner' => true,
                'combiner.query' => ['lexical', 'vector'],
                'combiner.algorithm' => 'rrf',
                'combiner.rrf.k' => $this->rrfK,
            ],
        ];

        // Preserve explicit requests to disable highlighting.
        if (($params->get('hl')[0] ?? 'true') !== 'false') {
            $params->set('hl', 'true');
            $params->set('hl.q', $lexicalQ);
        }

        // 4. OTIMIZAÇÃO CRÍTICA: Desativa os logs de debug do Solr que deixavam a busca lenta
        $params->remove('debugQuery');
        $params->remove('debug');

        // Add filters from original params if present
        $fq = $params->get('fq');
        if ($fq) {
            $combinedQuery['filter'] = $fq;
        }

        $startTime = microtime(true);
        $response = $this->connector->postJson(
            'combined',
            json_encode($combinedQuery),
            $params,
            sensitive: $this->embeddingService instanceof BrowserQueryVector
        );

        $this->log('debug', sprintf('HybridSearch: Solr combined search time: %.4f seconds', microtime(true) - $startTime));

        return $response;
    }

    /**
     * Build vector query node based on vector field cardinality.
     *
     * @param string $vectorString Vector literal for Solr parsers
     * @param string $allParents   Parent selector used for nested vectors
     *
     * @return array
     */
    protected function buildVectorQueryNode(string $vectorString, string $allParents): array
    {
        if ($this->queryParser === 'vectorSimilarity') {
            $vectorQuery = [
                'vectorSimilarity' => [
                    'f' => $this->vectorField,
                    'minReturn' => (float) $this->minScore,
                    'query' => $vectorString,
                ],
            ];
            if ($this->minTraverse !== null) {
                $vectorQuery['vectorSimilarity']['minTraverse'] = $this->minTraverse;
            }
        } else {
            $vectorQuery = [
                'knn' => [
                    'f' => $this->vectorField,
                    'topK' => $this->topK,
                    'query' => $vectorString,
                ],
            ];
            if ($this->earlyTermination) {
                $vectorQuery['knn']['earlyTermination'] = 'true';
            }
            if ($this->efSearchScaleFactor !== null) {
                $vectorQuery['knn']['efSearchScaleFactor'] = $this->efSearchScaleFactor;
            }
            if ($this->vectorMultivalued) {
                $vectorQuery['knn']['childrenOf'] = $allParents;
            }
        }

        if ($this->vectorMultivalued) {
            return [
                'parent' => [
                    'which' => $allParents,
                    'score' => 'max',
                    'query' => $vectorQuery,
                ],
            ];
        }

        return $vectorQuery;
    }
}
