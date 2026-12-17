<?php

namespace LAReferencia\RecordDriver;

use VuFind\RecordDriver\SolrDefault as VuFindSolrDefault;

class LAReferenciaSolrDefault extends VuFindSolrDefault
{
    /**
     * Both levels use the original probability, independently of area agreement.
     * Invalid cutoffs fall back as a pair. Scores are never clamped.
     */
    public static function lrThresholds(mixed $medium, mixed $high): array
    {
        if (is_numeric($medium) && is_numeric($high)
            && 0 < $medium && $medium < $high && $high < 1
        ) {
            return [(float)$medium, (float)$high];
        }
        return [0.30, 0.60];
    }

    public static function lrLevel(?float $score, array $thresholds): ?string
    {
        if ($score === null || !is_finite($score) || $score < 0 || $score > 1) {
            return null;
        }
        [$medium, $high] = $thresholds;
        return $score > $high ? 'high' : ($score >= $medium ? 'medium' : 'low');
    }

    /** Collect only displayable bibliographic values, without modifying the Solr record. */
    public function getLrBibliography(): array
    {
        $values = fn ($key) => array_values(array_unique($this->getFieldValues([$key])));
        $data = [
            'authors' => $values('author_facet') ?: array_values(array_unique($this->getFieldValues(['author', 'author2']))),
            'format' => $values('format'),
            'year' => $values('publishDate'),
            'language' => $values('language'),
            'institution' => $values('instname_str') ?: $values('institution'),
            'repository' => $values('reponame_str') ?: $values('collection'),
            'country' => $this->getCountry(),
            'access' => $values('eu_rights_str_mv'),
            'status' => $this->getStatus(),
            'keywords' => $this->getKeywords(),
            'links' => [],
            'ids' => [],
            'summary' => '',
        ];
        // A single Solr description may contain multiple abstracts separated by blank lines.
        // Fall back to summary only when no usable description remains.
        foreach (['description', 'summary'] as $field) {
            $paragraphs = [];
            foreach ($values($field) as $value) {
                foreach (preg_split('/(?:\R\h*){2,}/u', strip_tags($value)) ?: [] as $part) {
                    $text = trim($part);
                    if ($text !== '' && !preg_match('/^(Submitted by|Made available in DSpace|Approved for|Tribunal\s*:|No\. of bitstreams)/iu', $text)) {
                        $paragraphs[] = $text;
                    }
                }
            }
            if ($paragraphs) {
                $data['summary'] = implode("\n\n", array_unique($paragraphs));
                break;
            }
        }
        $ids = [];
        foreach ($this->getFieldValues(['url', 'identifier_str_mv', 'doi', 'identifier_uri_str_mv']) as $raw) {
            $id = trim($raw);
            if (preg_match('~^https?://~i', $id) && filter_var($id, FILTER_VALIDATE_URL)) {
                $data['links'][$id] = $id;
            }
            if (preg_match('~^(?:https?://(?:dx\.)?doi\.org/|doi:\s*)?(10\.\d{4,9}/\S+)$~iD', $id, $match)) {
                $ids['DOI'][$match[1]] = 'https://doi.org/' . $match[1];
            } elseif (preg_match('~^(?:https?://[^/]+/(?:[^/]+/)*handle/|https?://hdl\.handle\.net/|hdl:)([^/?#]+/[^?#]+)~i', $id, $match)) {
                $ids['Handle'][$match[1]] = 'https://hdl.handle.net/' . $match[1];
            }
        }
        foreach (['ISBN' => ['isbn', 'isbn_str_mv'], 'ISSN' => ['issn', 'issn_str_mv'],
                  'ARK' => ['identifier_dark_str'], 'OAI-PMH' => ['oai_identifier_str']] as $type => $fields) {
            foreach ($this->getFieldValues($fields) as $value) {
                $ids[$type][$value] = null;
            }
        }
        $data['ids'] = $ids;
        return $data;
    }

    /**
     * Keep independent predictions separate. Zero is a valid model score.
     * Solr multivalued license fields do not guarantee positional pairing.
     */
    public function getLrEnrichments(bool $publishField = false): array
    {
        $data = [];
        foreach (['area', 'field'] as $kind) {
            if ($kind === 'field' && !$publishField) {
                continue;
            }
            $prefix = 'prd_ford_' . $kind;
            $code = $this->getFieldValue($prefix . '_str_mv');
            if (!preg_match($kind === 'area' ? '/^[1-6]$/D' : '/^[1-6]\.\d+$/D', $code)) {
                continue;
            }
            $data[$kind] = ['code' => $code, 'scores' => []];
            foreach (['prob', 'adv'] as $metric) {
                $score = $this->getFieldValue($prefix . '_' . $metric . '_f');
                if (is_numeric($score) && is_finite((float)$score)) {
                    $data[$kind]['scores'][$metric] = (float)$score;
                }
            }
        }
        $goals = $this->getLrGoals();
        if ($goals) {
            $data['ods'] = $goals;
        }
        foreach (['license_l1', 'license_l2', 'rights_statement', 'rights_statement_l2', 'jurisdiction', 'copyright'] as $key) {
            $values = $this->getFieldValues(['enr_' . $key . '_str_mv']);
            if ($values) {
                $data[$key] = array_unique($values);
            }
        }
        return $data;
    }

    /**
     * Match scores by code, independent of Solr's ordering. Keep the facet
     * label without a score for legacy documents and conflicting pairs.
     *
     * @return array<string, float|null>
     */
    private function getLrGoals(): array
    {
        $goals = [];
        foreach ($this->getFieldValues(['prd_ods_str_mv']) as $code) {
            if (preg_match('/^ODS-(0[1-9]|1[0-7])$/D', $code)) {
                $goals[$code] = null;
            }
        }
        $scores = [];
        foreach ($this->getFieldValues(['prd_ods_prob_str_mv']) as $pair) {
            [$code, $raw] = array_pad(explode('|', $pair, 2), 2, null);
            if (!array_key_exists($code, $goals) || !is_numeric($raw)) {
                continue;
            }
            $score = (float)$raw;
            if ($score >= 0 && $score <= 1) {
                $scores[$code][] = $score;
            }
        }
        foreach ($scores as $code => $values) {
            if (min($values) === max($values)) {
                $goals[$code] = $values[0];
            }
        }
        ksort($goals);
        return $goals;
    }

    /**
     * Get all authors.
     *
     * @return array
     */
    public function getAllAuthors(): array
    {
        return $this->getFieldValues(['author_facet']);
    }

    /**
     * Get the access level.
     *
     * @return string
     */
    public function getAccessLevel(): string
    {
        return $this->getFieldValue('eu_rights_str_mv');
    }

    /**
     * Get the status.
     *
     * @return string
     */
    public function getStatus(): string
    {
        return $this->formatCamelCaseValue($this->getFieldValue('status_str'));
    }

    /**
     * Get the country for the record.
     *
     * @return string
     */
    public function getCountry(): string
    {
        return $this->getFieldValue('network_name_str');
    }

    /**
     * Get the institution.
     *
     * @return string
     */
    public function getInstitution(): string
    {
        return $this->getFieldValue('institution');
    }

    /**
     * Get the repository.
     *
     * @return string
     */
    public function getRepository(): string
    {
        return $this->getFieldValue('collection');
    }

    /**
     * Get the OAI identifier.
     *
     * @return string
     */
    public function getIdentifierOAI(): string
    {
        return $this->getFieldValue('oai_identifier_str');
    }

    /**
     * Get the keywords.
     *
     * @return array
     */
    public function getKeywords(): array
    {
        return array_values(array_unique($this->getFieldValues(['topic'])));
    }

    /**
     * Get all authors as one role.
     *
     * @return array
     */
    public function getAllAuthorsOneRole(): array
    {
        $allAuthors = parent::getDeduplicatedAuthors();
        $allAuthors2 = $allAuthors;
        $this->replaceKey($allAuthors2, 'secondary', 'primary');

        return array_merge_recursive($allAuthors, $allAuthors2);
    }

    /**
     * Get a single Solr field value.
     *
     * @param string $field Field name
     *
     * @return string
     */
    protected function getFieldValue(string $field): string
    {
        $values = $this->getFieldValues([$field]);
        return (string)($values[0] ?? '');
    }

    /**
     * Get values from one or more Solr fields.
     *
     * @param array $fields Field names
     *
     * @return array
     */
    protected function getFieldValues(array $fields): array
    {
        $values = [];
        foreach ($fields as $field) {
            $fieldValue = $this->fields[$field] ?? [];
            $fieldValues = is_array($fieldValue) ? $fieldValue : [$fieldValue];
            foreach ($fieldValues as $value) {
                if ($value !== '' && $value !== null) {
                    $values[] = $value;
                }
            }
        }
        return $values;
    }

    /**
     * Replace a key in an array.
     *
     * @param array  $array  Array to update
     * @param string $oldKey Existing key
     * @param string $newKey Replacement key
     *
     * @return void
     */
    protected function replaceKey(array &$array, string $oldKey, string $newKey): void
    {
        if (array_key_exists($oldKey, $array)) {
            $array[$newKey] = $array[$oldKey];
            unset($array[$oldKey]);
        }
    }

    /**
     * Format a camelCase Solr value for display.
     *
     * @param string $value Value to format
     *
     * @return string
     */
    protected function formatCamelCaseValue(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $mappedValues = [
            'openAccess' => 'Open access',
            'publishedVersion' => 'Published version',
        ];
        if (isset($mappedValues[$value])) {
            return $mappedValues[$value];
        }

        $value = preg_replace('/(?<!^)[A-Z]/', ' $0', $value);
        $value = preg_replace('/\s+/', ' ', $value);
        return ucfirst(strtolower(trim($value)));
    }
}
