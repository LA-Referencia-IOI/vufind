<?php

namespace VuFind\Service\SemanticSearch;

use Laminas\Session\Container;

/** Holds only the reviewed, allow-listed diagnostic until the visitor submits it. */
final class ProblemReport
{
    public const ID = 'SemanticSearchProblem';

    public static function issue(Container $session, array $input, array $settings = []): string
    {
        $allowed = [
            'failure' => ['missing', 'unsupported', 'timeout', 'memory', 'network', 'access', 'unavailable', 'invalid', 'stopped', 'interrupted'],
            'stage' => ['loading', 'cache', 'download', 'prepare', 'infer', 'search'],
            'panel' => ['both', 'SemanticSearch', 'HybridSearch', 'page'],
            'backend' => ['webgpu', 'wasm'],
            'browser' => ['Firefox', 'Edge', 'Chrome', 'Safari'],
            'revision' => [BrowserQueryVector::configuration($settings)['revision']],
        ];
        $parts = [];
        foreach ($allowed as $key => $values) {
            $value = $input[$key] ?? null;
            if (in_array($value, $values, true)) {
                $parts[] = "$key=$value";
            }
        }
        $seconds = filter_var($input['elapsed'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'max_range' => 86400],
        ]);
        if ($seconds !== false && isset($input['elapsed'])) {
            $parts[] = "elapsed={$seconds}s";
        }
        $token = bin2hex(random_bytes(24));
        $entries = array_filter($session->entries ?? [], fn ($entry) => $entry['expires'] >= time());
        $entries = array_slice($entries, -7, null, true);
        $entries[$token] = ['expires' => time() + 3600, 'diagnostic' => implode(' · ', $parts)];
        $session->entries = $entries;
        return $token;
    }
}
