<?php

namespace VuFind\Service\SemanticSearch;

use Laminas\Http\Request;

/** A browser vector is available only inside the validated search callback. */
final class BrowserQueryVector implements QueryVectorProviderInterface
{

    /** Public model identity shared with the browser and request validation. */
    public static function configuration(array $settings = []): array
    {
        $model = $settings['browser_model'] ?? '';
        $revision = $settings['browser_revision'] ?? '';
        $modelId = $settings['browser_model_id'] ?? '';
        if (!preg_match('~^[A-Za-z0-9][A-Za-z0-9._-]*/[A-Za-z0-9][A-Za-z0-9._-]*$~D', $model)
            || !preg_match('/^[a-f0-9]{40}$/D', $revision)
            || !preg_match('~^[A-Za-z0-9][A-Za-z0-9._-]*/[A-Za-z0-9][A-Za-z0-9._-]*$~D', $modelId)
        ) {
            throw new \InvalidArgumentException('Invalid browser embedding configuration');
        }
        return compact('model', 'revision', 'modelId');
    }

    public function __construct(private array $settings = [])
    {
    }

    private ?array $vector = null;
    private ?string $query = null;

    public function active(): bool
    {
        return $this->vector !== null;
    }

    public function embed(string $text): array
    {
        if (!$this->active() || EmbeddingService::normalizeText($text) !== $this->query) {
            throw new \DomainException('browser_vector_required');
        }
        return $this->vector;
    }

    public function withRequest(Request $request, callable $search): mixed
    {
        $body = $request->getContent();
        if (strlen($body) > 32768) {
            throw new \LengthException('vector_body_too_large');
        }
        $type = $request->getHeaders()->get('Content-Type');
        if (!$request->isPost() || !$type || strtolower(trim(explode(';', $type->getFieldValue())[0])) !== 'application/json') {
            throw new \DomainException('browser_vector_required');
        }
        $data = json_decode($body, false, 8);
        $vector = $data->vector ?? null;
        $lookFor = $request->getQuery('lookfor');
        $config = self::configuration($this->settings);
        if (!is_string($lookFor) || !is_string($data->query ?? null)
            || $data->query === '' || mb_strlen($data->query) > 2000
            || $data->query !== EmbeddingService::normalizeText($lookFor)
            || ($data->model ?? null) !== $config['model'] || ($data->revision ?? null) !== $config['revision']
            || ($data->modelId ?? null) !== $config['modelId']
            || ($data->precision ?? null) !== 'q8' || ($data->task ?? null) !== 'retrieval-query'
            || !is_array($vector) || count($vector) !== 512
        ) {
            throw new \DomainException('invalid_browser_vector');
        }
        $norm = 0.0;
        foreach ($vector as $value) {
            if ((!is_int($value) && !is_float($value)) || !is_finite($value)) {
                throw new \DomainException('invalid_browser_vector');
            }
            $norm += $value * $value;
        }
        if (abs($norm - 1) >= 0.002) {
            throw new \DomainException('invalid_browser_vector');
        }
        $this->vector = $vector;
        $this->query = $data->query;
        try {
            return $search();
        } finally {
            $this->query = $this->vector = null;
        }
    }
}
