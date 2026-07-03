<?php

namespace GenAI\OpenApi\Web;

use GenAI\Boot\AppProperty;
use GenAI\Http\Response;
use GenAI\Web\Attribute\Controller;
use GenAI\Web\Attribute\GetMapping;

/**
 * Serves the generated API docs:
 *   GET /openapi.json  - the compiled OpenAPI document (Cache\OpenApi)
 *   GET /docs          - Swagger UI (loads swagger-ui-dist from a CDN, points at
 *                        /openapi.json). Needs internet for the CDN assets.
 *
 * Scanned automatically (extra.genai.scan), so installing genai/openapi adds both
 * routes with no app wiring. Runtime class (PHP 5.3-safe).
 */
#[Controller]
class DocsController
{
    private $app;

    public function __construct(AppProperty $app)
    {
        $this->app = $app;
    }

    #[GetMapping('/openapi.json')]
    public function spec()
    {
        $json = class_exists('Cache\\OpenApi') ? \Cache\OpenApi::json() : '{}';
        return new Response($json, 200, array('Content-Type' => 'application/json; charset=UTF-8'));
    }

    #[GetMapping('/docs')]
    public function ui()
    {
        $url  = json_encode($this->app->getBasePath() . '/openapi.json');
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>API docs</title>'
            . '<link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist/swagger-ui.css">'
            . '</head><body><div id="swagger-ui"></div>'
            . '<script src="https://unpkg.com/swagger-ui-dist/swagger-ui-bundle.js"></script>'
            . '<script>window.onload=function(){SwaggerUIBundle({url:' . $url . ',dom_id:"#swagger-ui"});};</script>'
            . '</body></html>';

        return new Response($html, 200);
    }
}
