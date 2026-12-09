<?php

namespace VuFindSearch\Backend\SemanticSearch;

use VuFindSearch\Backend\Exception\BackendException;
use VuFindSearch\Backend\Solr\Backend as SolrBackend;
use VuFindSearch\Backend\Solr\Connector;
use VuFindSearch\ParamBag;
use VuFindSearch\Query\AbstractQuery;
use VuFindSearch\Query\Query;
use VuFind\Service\SemanticSearch\BrowserQueryVector;
use VuFind\Service\SemanticSearch\EmbeddingService;
use VuFind\Service\SemanticSearch\QueryVectorProviderInterface;

use function sprintf;

/**
 * SOLR Semantic search backend.
 *
 * @category VuFind
 * @package  Search
 * @author   Jesiel Viana <jesielviana@gmail.com>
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
     * Minimum score for k-NN search.
     *
     * @var float
     */
    protected $minScore;

    /**
     * Top K results for k-NN search.
     *
     * @var int
     */
    protected $topK;

    /**
     * Query parser type.
     *
     * @var string
     */
    protected $queryParser;

    /**
     * Whether vector field is multivalued/nested.
     *
     * @var bool
     */
    protected $vectorMultivalued;

    /** @var bool Whether highlighting is enabled for this backend. */
    protected $highlightEnabled;

    /**
     * Constructor.
     *
     * @param Connector        $connector        SOLR connector
     * @param QueryVectorProviderInterface $embeddingService Embedding Service
     * @param string           $vectorField      Vector field name
     * @param float            $minScore         Minimum score
     * @param int              $topK             Top K results
     * @param string           $queryParser      Query parser type
     * @param bool             $vectorMultivalued Whether vector field is multivalued
     * @param bool             $highlightEnabled Whether highlighting is enabled
     * @param ?float           $minTraverse      Minimum similarity for graph traversal
     * @param bool             $earlyTermination Enable knn earlyTermination
     * @param ?float           $efSearchScaleFactor knn efSearchScaleFactor
     */
    public function __construct(
        Connector $connector,
        QueryVectorProviderInterface $embeddingService,
        $vectorField,
        $minScore,
        $topK = 10,
        $queryParser = 'knn',
        $vectorMultivalued = true,
        $highlightEnabled = true,
        protected ?float $minTraverse = null,
        protected bool $earlyTermination = true,
        protected ?float $efSearchScaleFactor = null
    ) {
        parent::__construct($connector);
        $this->embeddingService = $embeddingService;
        $this->vectorField = $vectorField;
        $this->minScore = $minScore;
        $this->topK = $topK;
        $this->queryParser = $queryParser;
        $this->vectorMultivalued = (bool) $vectorMultivalued;
        $this->highlightEnabled = (bool) $highlightEnabled;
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

        // 1. Evitar busca semântica para chamadas secundárias com rows=0 (ex: spellcheck)
        if ($limit === 0) {
            return parent::rawJsonSearch($query, $offset, $limit, $params);
        }

        $this->injectResponseWriter($params);
        $params->set('rows', $limit);
        $params->set('start', $offset);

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

        $embeddingArray = $this->embeddingService->embed($lookFor);

        if (!$embeddingArray) {
            throw new BackendException('Problem connecting to Embedding API.');
        }

        $vectorString = '[' . implode(',', $embeddingArray) . ']';
        $semanticQuery = $this->buildSemanticQuery($params, $vectorString);

        // Constrói parâmetros padrão do VuFind
        $params->mergeWith($this->getQueryBuilder()->build($query, $params));

        if ($semanticQuery) {
            $params->set('q', $semanticQuery);
            $params->remove('qf');
            $params->remove('qt');
            $params->remove('defType');
            $params->remove('mm');

            // Garante que o score seja retornado sem forçar fl=*
            $fl = (array) $params->get('fl');
            if (!empty($fl)) {
                if (!str_contains(implode(',', $fl), 'score')) {
                    $params->add('fl', 'score');
                }
            } else {
                $params->set('fl', '*,score');
            }
        }

        // Highlight matching words independently of the vector query and its score.
        if (($params->get('hl')[0] ?? 'false') === 'true') {
            $params->set('hl.q', '{!lucene q.op=OR v=$semanticHighlightQuery}');
            $params->set('semanticHighlightQuery', $lookFor);
        }

        $startTime = microtime(true);
        $response = $this->connector->search($params, sensitive: $this->embeddingService instanceof BrowserQueryVector);

        $this->log('debug', sprintf('SemanticSearch: Solr search time: %.4f seconds', microtime(true) - $startTime));

        return $response;
    }

    /**
     * Build semantic query based on vector field cardinality.
     *
     * @param ParamBag $params       Search params
     * @param string   $vectorString Vector literal for Solr parsers
     *
     * @return string
     */
    protected function buildSemanticQuery(ParamBag $params, string $vectorString): string
    {
        if ($this->queryParser === 'vectorSimilarity') {
            $traverse = $this->minTraverse === null ? '' : sprintf(' minTraverse=%F', $this->minTraverse);
            $vectorQuery = sprintf(
                '{!vectorSimilarity f=%s minReturn=%F%s}%s',
                $this->vectorField,
                $this->minScore,
                $traverse,
                $vectorString
            );
        } else {
            $earlyTermination = $this->earlyTermination ? ' earlyTermination=true' : '';
            if ($this->efSearchScaleFactor !== null) {
                $earlyTermination .= sprintf(' efSearchScaleFactor=%s', $this->efSearchScaleFactor);
            }
            $childrenOf = $this->vectorMultivalued ? ' childrenOf=$allParents' : '';
            $vectorQuery = sprintf(
                '{!knn f=%s topK=%d%s%s}%s',
                $this->vectorField,
                $this->topK,
                $earlyTermination,
                $childrenOf,
                $vectorString
            );
        }

        if ($this->vectorMultivalued) {
            $params->set('children.q', $vectorQuery);
            $params->set('allParents', '*:* -_nest_path_:*');
            return '{!parent which=$allParents score=max v=$children.q}';
        }

        return $vectorQuery;
    }
}
