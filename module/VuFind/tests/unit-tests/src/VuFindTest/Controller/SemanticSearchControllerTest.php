<?php

/**
 * SemanticSearchController Test Class
 *
 * PHP version 8
 *
 * @category VuFind
 * @package  Tests
 */

namespace VuFindTest\Controller;

use VuFind\Controller\SemanticSearchController;

/**
 * SemanticSearchController Test Class
 *
 * @category VuFind
 * @package  Tests
 */
class SemanticSearchControllerTest extends \PHPUnit\Framework\TestCase
{
    use \VuFindTest\Feature\ReflectionTrait;

    /**
     * Test constructor sets search class id.
     *
     * @return void
     */
    public function testConstructorSetsSearchClassId(): void
    {
        $controller = new SemanticSearchController(new \VuFindTest\Container\MockContainer($this));
        $this->assertEquals('SemanticSearch', $this->getProperty($controller, 'searchClassId'));
    }

    /**
     * Blank searches use the normal results action without a vector provider.
     *
     * @return void
     */
    public function testBrowserBrowseBypassesVectorValidation(): void
    {
        $controller = $this->getMockBuilder(SemanticSearchController::class)
            ->setConstructorArgs([new \VuFindTest\Container\MockContainer($this)])
            ->onlyMethods(['getRequest', 'getService'])
            ->getMock();
        $request = new \Laminas\Http\Request();
        $request->getQuery()->set('lookfor', " \t ");
        $controller->method('getRequest')->willReturn($request);
        $controller->expects($this->never())->method('getService');

        $result = new \Laminas\View\Model\ViewModel();
        $browse = fn () => $result;
        $this->assertSame($result, $this->callMethod($controller, 'browserVectorSearch', [$browse]));
        $this->assertSame($result, $this->callMethod($controller, 'browserVectorSearch', [$browse, true]));
    }

    /**
     * An out-of-range page or record jump produces a browser navigation response.
     *
     * @return void
     */
    public function testBrowserSearchReturnsTypedNavigation(): void
    {
        $controller = $this->getMockBuilder(SemanticSearchController::class)
            ->setConstructorArgs([new \VuFindTest\Container\MockContainer($this)])
            ->onlyMethods(['getRequest', 'browserVectorOnly'])
            ->getMock();
        $request = new \Laminas\Http\Request();
        $request->setMethod('POST');
        $controller->method('getRequest')->willReturn($request);
        $controller->method('browserVectorOnly')->willReturn(true);
        $redirect = new \Laminas\Http\Response();
        $redirect->setStatusCode(302);
        $url = '/SemanticSearch/Results?lookfor=test&page=2';
        $redirect->getHeaders()->addHeaderLine('Location', $url);

        $result = $this->callMethod($controller, 'prepareSearchNavigation', [$redirect]);

        $this->assertSame(200, $result->getStatusCode());
        $this->assertFalse($result->getHeaders()->has('Location'));
        $this->assertSame('navigate', $result->getHeaders()->get('X-VuFind-Vector')->getFieldValue());
        $this->assertSame(['url' => $url], json_decode($result->getContent(), true));
    }
}

