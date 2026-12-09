<?php

namespace VuFindTest\Service\SemanticSearch;

use Laminas\Http\Request;
use PHPUnit\Framework\TestCase;
use VuFind\Service\SemanticSearch\BrowserQueryVector;

class BrowserQueryVectorTest extends TestCase
{
    private function settings(): array
    {
        return [
            'browser_model' => 'example/model',
            'browser_revision' => str_repeat('a', 40),
            'browser_model_id' => 'example/onnx',
        ];
    }

    private function request(array $changes = []): Request
    {
        $request = new Request();
        $request->setMethod('POST');
        $request->getQuery()->set('lookfor', 'Hello');
        $request->getHeaders()->addHeaderLine('Content-Type', 'application/json');
        $request->setContent(json_encode(array_replace([
            'query' => 'hello', 'model' => $this->settings()['browser_model'],
            'revision' => $this->settings()['browser_revision'], 'modelId' => $this->settings()['browser_model_id'],
            'precision' => 'q8',
            'task' => 'retrieval-query', 'vector' => array_merge([1], array_fill(0, 511, 0)),
        ], $changes)));
        return $request;
    }

    public function testVectorIsScopedToMatchingQueryAndClearedOnException(): void
    {
        $provider = new BrowserQueryVector($this->settings());
        try {
            $provider->withRequest($this->request(), function () use ($provider) {
                $this->assertCount(512, $provider->embed('HELLO'));
                $provider->embed('another query');
            });
            $this->fail('A different query must be rejected');
        } catch (\DomainException $e) {
            $this->assertSame('browser_vector_required', $e->getMessage());
        }
        $this->assertFalse($provider->active());
    }

    public function testRejectsInvalidVectorAndModel(): void
    {
        foreach ([['vector' => [1]], ['vector' => array_fill(0, 512, 0)], ['model' => 'other'], ['modelId' => 'example/stale']] as $change) {
            $provider = new BrowserQueryVector($this->settings());
            try {
                $provider->withRequest($this->request($change), fn () => $this->fail('Invalid request accepted'));
                $this->fail('Invalid request accepted');
            } catch (\DomainException $e) {
                $this->assertSame('invalid_browser_vector', $e->getMessage());
                $this->assertFalse($provider->active());
            }
        }
    }
    public function testMissingModelIdIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        BrowserQueryVector::configuration([]);
    }

    public function testIniConfigurationControlsValidation(): void
    {
        $revision = str_repeat('b', 40);
        $settings = [
            'browser_model' => 'example/ini-model',
            'browser_revision' => $revision,
            'browser_model_id' => 'example/ini-onnx',
        ];
        $this->assertSame([
            'model' => 'example/ini-model', 'revision' => $revision, 'modelId' => 'example/ini-onnx',
        ], BrowserQueryVector::configuration($settings));
        $provider = new BrowserQueryVector($settings);
        $result = $provider->withRequest(
            $this->request(['model' => 'example/ini-model', 'revision' => $revision, 'modelId' => 'example/ini-onnx']),
            fn () => $provider->embed('hello')
        );
        $this->assertCount(512, $result);
    }
}
