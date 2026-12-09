<?php

namespace VuFind\Controller;

use Laminas\Http\Response;
use VuFind\Service\SemanticSearch\BrowserQueryVector;
use VuFind\Service\SemanticSearch\EmbeddingService;
use VuFindSearch\Backend\Exception\BackendException;

trait BrowserVectorSearchTrait
{
    protected function browserVectorOnly(): bool
    {
        return ($this->getConfigArray('embedding')['Embedding']['query_vector_source'] ?? 'server') === 'browser_only';
    }

    /**
     * Check whether the request is a blank search that can browse without a vector.
     *
     * @return bool
     */
    protected function isBrowserVectorBrowse(): bool
    {
        $request = $this->getRequest();
        $query = $request->getQuery('lookfor', '');
        return $request->isGet() && is_string($query) && EmbeddingService::normalizeText($query) === '';
    }

    protected function prepareSearchNavigation(Response $response): Response
    {
        if (!$this->getRequest()->isPost() || !$this->browserVectorOnly()) {
            return $response;
        }
        $headers = $response->getHeaders();
        $location = $headers->get('Location');
        if (!$location) {
            return $response;
        }
        $url = $location->getFieldValue();
        $headers->removeHeader($location);
        $headers->addHeaderLine('Content-Type', 'application/json');
        $headers->addHeaderLine('X-VuFind-Vector', 'navigate');
        $response->setStatusCode(200);
        $response->setContent(json_encode(['url' => $url], JSON_THROW_ON_ERROR));
        return $response;
    }

    protected function browserVectorSearch(callable $search, bool $panel = false)
    {
        if ($this->isBrowserVectorBrowse()) {
            return $search();
        }
        $provider = $this->getService(BrowserQueryVector::class);
        // CombinedController forwards a validated request to the independent controller.
        if ($provider->active()) {
            return $search();
        }
        if (!$panel && $this->getRequest()->isGet()) {
            $savedId = $this->params()->fromQuery('saved', false);
            if ($savedId !== false) {
                return $this->redirectToSavedSearch($savedId);
            }
            $view = $this->createViewModel(['query' => $this->params()->fromQuery('lookfor', ''), 'searchClassId' => $this->searchClassId]);
            $view->setTemplate('search/browser-vector-page');
            return $view;
        }
        $response = $this->getResponse();
        $response->getHeaders()->addHeaderLine('Cache-Control', 'private, no-store');
        try {
            $result = $provider->withRequest($this->getRequest(), $search);
            if ($panel) {
                if (!$response->getHeaders()->has('X-VuFind-Vector')) {
                    $response->getHeaders()->addHeaderLine('X-VuFind-Vector', 'results');
                }
                return $result;
            }
            if (!$result instanceof \Laminas\View\Model\ViewModel) {
                return $result;
            }
            $response->getHeaders()->addHeaderLine('X-VuFind-Vector', 'results');
            // Native GET links let the browser supply its cached vector on every page.
            $result->results->getOptions()->setLoadResultsWithJs(false);
            $renderer = $this->getViewRenderer();
            $html = $renderer->render(strtolower($this->searchClassId) . '/results', $result->getVariables());
            $response->getHeaders()->addHeaderLine('Content-Type', 'text/html; charset=UTF-8');
            $response->setContent($renderer->plugin('assetManager')->outputHeaderAssets() . $html);
            return $response;
        } catch (\DomainException $e) {
            $status = 422;
            $code = 'invalid_browser_vector';
        } catch (\LengthException $e) {
            $status = 413;
            $code = 'vector_body_too_large';
        } catch (BackendException $e) {
            $status = 503;
            $code = 'search_unavailable';
        }
        $response->setStatusCode($status);
        $response->getHeaders()->addHeaderLine('Content-Type', 'application/json');
        $response->setContent(json_encode(['error' => $code]));
        return $response;
    }
}
