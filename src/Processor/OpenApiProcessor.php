<?php

namespace GenAI\OpenApi\Processor;

use GenAI\Attribute\AttributeProcessor;
use GenAI\Attribute\Context;
use GenAI\Web\Attribute\RestController;
use GenAI\Web\Attribute\Route;

/**
 * Builds an OpenAPI 3 document from the same attributes the rest of the stack
 * already scans — so the API docs come for free at compile time, with no runtime
 * cost. Mirrors how RouteProcessor/ValidationProcessor bake their caches.
 *
 * For every #[Route] (incl. #[GetMapping] etc.) on a #[RestController] it records
 * the path + method, the summary/description from the mapping attribute, the tag
 * from the #[RestController], path parameters (from {braces}), and — if an action
 * takes a GenAI\Web\Form parameter — a request-body schema built from that class.
 * Form fields' validation attributes (anything exposing rule(): #[NotBlank],
 * #[Email], #[Length], #[Pattern]) become schema facets (required / format /
 * min/maxLength / pattern). HTML #[Controller]s are skipped (they aren't a JSON API).
 *
 * The result is baked into Cache\OpenApi::json(); always emitted (empty paths if
 * there are no REST routes) so the docs controller can rely on it.
 *
 * Build-time only (PHP 8); the file it writes is PHP 5.3-safe.
 */
class OpenApiProcessor implements AttributeProcessor
{
    private $operations = [];   // path => method => operation
    private $schemas = [];      // schema name => schema array
    private $tags = [];         // tag name => description (for the top-level tags list)
    private $securitySchemes = [];   // scheme key => definition (components.securitySchemes)

    public function getAttributeClass(): string
    {
        return Route::class;    // matches GetMapping/PostMapping/... (subclasses)
    }

    public function process(object $attribute, \Reflector $target): void
    {
        if (!$target instanceof \ReflectionMethod) {
            return;
        }
        $class = $target->getDeclaringClass();
        $rest  = $class->getAttributes(RestController::class);
        if (!$rest) {
            return;     // only document JSON/REST controllers
        }
        $rc = $rest[0]->newInstance();

        $path = $this->joinPath($rc->path, $attribute->path);
        $verb = strtolower($attribute->method);

        $op = ['responses' => ['200' => ['description' => 'OK']]];

        // Docs come straight off the mapping + controller attributes.
        if (isset($attribute->summary) && $attribute->summary !== '') {
            $op['summary'] = $attribute->summary;
        }
        if (isset($attribute->description) && $attribute->description !== null) {
            $op['description'] = $attribute->description;
        }
        if ($rc->tag !== '') {
            $op['tags'] = [$rc->tag];
            if (!isset($this->tags[$rc->tag])) {
                $this->tags[$rc->tag] = ($rc->description !== null) ? $rc->description : '';
            }
        }

        if (preg_match_all('/\{(\w+)\}/', $path, $m)) {
            $params = [];
            foreach ($m[1] as $name) {
                $params[] = ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']];
            }
            $op['parameters'] = $params;
        }

        foreach ($target->getParameters() as $p) {
            $type = $p->getType();
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin() && is_a($type->getName(), 'GenAI\\Web\\Form', true)) {
                $name = $this->collectSchema($type->getName());
                $op['requestBody'] = [
                    'required' => true,
                    'content'  => ['application/json' => ['schema' => $this->ref($name)]],
                ];
                break;
            }
        }

        // Success (200) body — first an explicit response: ("[]" => array of)...
        if (isset($attribute->response) && $attribute->response !== null && $attribute->response !== '') {
            $resp   = $attribute->response;
            $isList = (substr($resp, -2) === '[]');
            if ($isList) {
                $resp = substr($resp, 0, -2);
            }
            $name   = $this->collectSchema($resp);
            $schema = $isList ? ['type' => 'array', 'items' => $this->ref($name)] : $this->ref($name);
            $op['responses']['200']['content'] = ['application/json' => ['schema' => $schema]];
        } else {
            // ...otherwise a declared return type, if any. (PHP 7+ source only — the
            // PHP 5.3 runtime can't have return-type declarations, so this is a no-op
            // there and you use response: instead.)
            $rt = $target->getReturnType();
            if ($rt instanceof \ReflectionNamedType && !$rt->isBuiltin() && class_exists($rt->getName())) {
                $name = $this->collectSchema($rt->getName());
                $op['responses']['200']['content'] = ['application/json' => ['schema' => $this->ref($name)]];
            }
        }

        // Error responses — the mapping's errorCodes: [404, 422, 500]. Each is
        // documented with the one shared Error schema, so the API's errors all
        // look the same; the description is the standard HTTP reason phrase.
        if (isset($attribute->errorCodes) && $attribute->errorCodes) {
            foreach ($attribute->errorCodes as $code) {
                $code   = (int) $code;
                $phrase = \GenAI\Http\Response::reasonPhrase($code);   // the canonical list lives in php-http
                if ($phrase === '') {
                    throw new \RuntimeException(
                        'Unknown HTTP status ' . $code . ' in errorCodes on '
                        . $class->getName() . '::' . $target->getName()
                        . '() — add it to GenAI\\Http\\Response, or use a defined status.'
                    );
                }
                $this->ensureErrorSchema();
                $op['responses'][(string) $code] = [
                    'description' => $phrase,
                    'content'     => ['application/json' => ['schema' => $this->ref('Error')]],
                ];
            }
        }

        // Security: a named scheme on the mapping (#[GetMapping(..., security: 'bearer')])
        // → the operation requires it, and the scheme is declared in components so the
        // generated client knows how to send the credential.
        if (isset($attribute->security) && $attribute->security !== null && $attribute->security !== '') {
            $op['security'] = [[$this->securityScheme($attribute->security) => []]];
        }

        // operationId: the controller METHOD name (clean client method names). Carry the
        // controller short name alongside so compile() can disambiguate collisions
        // across controllers (operationId must be unique across the whole document).
        $op['operationId'] = $target->getName();
        $op['x-controller'] = preg_replace('/Controller$/', '', $this->shortName($class->getName()));

        $this->operations[$path][$verb] = $op;
    }

    /**
     * Register (once) the security scheme a mapping asks for and return its key, used
     * both in components.securitySchemes and the operation's security requirement.
     * 'bearer' -> HTTP bearer token; 'apiKey' -> the X-KidSafe-Token header.
     */
    private function securityScheme($name)
    {
        if ($name === 'apiKey') {
            $this->securitySchemes['apiKeyAuth'] = ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-KidSafe-Token'];
            return 'apiKeyAuth';
        }
        // default / 'bearer'
        $this->securitySchemes['bearerAuth'] = ['type' => 'http', 'scheme' => 'bearer'];
        return 'bearerAuth';
    }

    public function compile(Context $context): void
    {
        $title   = 'API';
        $version = '1.0.0';
        $base    = '';
        $ini = $context->config('app.ini');
        if (is_file($ini)) {
            $cfg = parse_ini_file($ini, true);
            if (isset($cfg['app']['name'])) { $title = $cfg['app']['name'] . ' API'; }
            if (isset($cfg['app']['basePath'])) { $base = $cfg['app']['basePath']; }
        }

        $this->dedupeOperationIds();

        $components = ['schemas' => $this->schemas ?: new \stdClass()];
        if ($this->securitySchemes) {
            $components['securitySchemes'] = $this->securitySchemes;
        }

        $doc = [
            'openapi'    => '3.0.3',
            'info'       => ['title' => $title, 'version' => $version],
            'servers'    => [['url' => $base !== '' ? $base : '/']],
            'paths'      => $this->operations ?: new \stdClass(),
            'components' => $components,
        ];
        if ($this->tags) {
            foreach ($this->tags as $name => $desc) {
                $doc['tags'][] = ['name' => $name, 'description' => $desc];
            }
        }
        $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        $source = "<?php\n\n"
            . "namespace Cache;\n\n"
            . "// Generated by GenAI\\OpenApi\\Processor\\OpenApiProcessor - do not edit by hand.\n\n"
            . "class OpenApi\n{\n"
            . "    public static function json()\n    {\n"
            . "        return " . var_export($json, true) . ";\n"
            . "    }\n}\n";

        file_put_contents($context->output('OpenApi.php'), $source);
    }

    /**
     * Finalize operationIds: keep the clean method name where it's unique across the
     * whole document; for a name used by more than one controller, prefix it with the
     * controller (e.g. two `list` actions become `campaignList` / `blocklistList`) so
     * the spec stays valid. Then strip the internal x-controller marker.
     */
    private function dedupeOperationIds()
    {
        $counts = [];
        foreach ($this->operations as $verbs) {
            foreach ($verbs as $op) {
                if (isset($op['operationId'])) {
                    $id = $op['operationId'];
                    $counts[$id] = isset($counts[$id]) ? $counts[$id] + 1 : 1;
                }
            }
        }
        foreach ($this->operations as $path => $verbs) {
            foreach ($verbs as $verb => $op) {
                if (isset($op['operationId'])) {
                    $ctrl = isset($op['x-controller']) ? $op['x-controller'] : '';
                    if ($counts[$op['operationId']] > 1 && $ctrl !== '') {
                        $op['operationId'] = lcfirst($ctrl) . ucfirst($op['operationId']);
                    }
                }
                unset($op['x-controller']);
                $this->operations[$path][$verb] = $op;
            }
        }
    }

    /**
     * Build (once) a component schema for a class. A #[Dto] is described by its
     * getters and their return types (matching how the serializer emits it); any
     * other class (a Form/request body) by its properties + validation constraints.
     */
    private function collectSchema($class)
    {
        $name = $this->shortName($class);
        if (isset($this->schemas[$name])) {
            return $name;
        }
        $this->schemas[$name] = ['type' => 'object'];   // reserve, so nested refs don't loop

        $rc = new \ReflectionClass($class);
        $this->schemas[$name] = $rc->getAttributes('GenAI\\Dto\\Attribute\\Dto')
            ? $this->dtoSchema($rc)
            : $this->formSchema($rc);

        return $name;
    }

    /** Schema from a #[Dto]'s getXxx()/isXxx() getters; types from their return types. */
    private function dtoSchema(\ReflectionClass $rc)
    {
        $props = [];
        foreach ($rc->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->isStatic() || $m->getNumberOfRequiredParameters() !== 0) {
                continue;
            }
            $n = $m->getName();
            if (strpos($n, 'get') === 0 && strlen($n) > 3) {
                $field = lcfirst(substr($n, 3));
            } elseif (strpos($n, 'is') === 0 && strlen($n) > 2) {
                $field = lcfirst(substr($n, 2));
            } else {
                continue;
            }
            $props[$field] = $this->schemaFromReturn($m);
        }

        return ['type' => 'object', 'properties' => $props ?: new \stdClass()];
    }

    /** A getter's return type → schema node (nested non-builtin class => $ref). */
    private function schemaFromReturn(\ReflectionMethod $m)
    {
        $rt = $m->getReturnType();
        if ($rt instanceof \ReflectionNamedType) {
            if (!$rt->isBuiltin() && class_exists($rt->getName())) {
                return $this->ref($this->collectSchema($rt->getName()));
            }
            $map = ['int' => 'integer', 'bool' => 'boolean', 'float' => 'number', 'array' => 'array', 'string' => 'string'];
            $t = $rt->getName();
            return ['type' => isset($map[$t]) ? $map[$t] : 'string'];
        }
        return ['type' => 'string'];
    }

    /** Schema from a Form/request class: properties + their validation constraints. */
    private function formSchema(\ReflectionClass $rc)
    {
        $props = [];
        $required = [];
        foreach ($rc->getProperties() as $prop) {
            $field  = $prop->getName();
            $schema = ['type' => $this->typeFromDoc($prop)];   // @var hint (props are untyped on 5.3)
            foreach ($prop->getAttributes() as $a) {
                $rule = $this->ruleOf($a);
                $type = isset($rule['type']) ? $rule['type'] : '';
                if ($type === 'notblank') {
                    $required[] = $field;
                } elseif ($type === 'email') {
                    $schema['format'] = 'email';
                } elseif ($type === 'length') {
                    if (isset($rule['min']) && $rule['min'] !== null) { $schema['minLength'] = $rule['min']; }
                    if (isset($rule['max']) && $rule['max'] !== null) { $schema['maxLength'] = $rule['max']; }
                } elseif ($type === 'pattern' && isset($rule['regex'])) {
                    $schema['pattern'] = trim($rule['regex'], '/');
                }
            }
            $props[$field] = $schema;
        }

        $s = ['type' => 'object', 'properties' => $props ?: new \stdClass()];
        if ($required) {
            $s['required'] = array_values(array_unique($required));
        }
        return $s;
    }

    private function ref($name)
    {
        return ['$ref' => '#/components/schemas/' . $name];
    }

    /** The one shared error shape every errorCodes entry points at. */
    private function ensureErrorSchema()
    {
        if (!isset($this->schemas['Error'])) {
            $this->schemas['Error'] = [
                'type'       => 'object',
                'properties' => ['code' => ['type' => 'integer'], 'message' => ['type' => 'string']],
                'required'   => ['code', 'message'],
            ];
        }
    }

    /** Map a property's @var docblock to an OpenAPI type (props are untyped on 5.3). */
    private function typeFromDoc(\ReflectionProperty $prop)
    {
        $doc = $prop->getDocComment();
        if ($doc && preg_match('/@var\s+\\??([a-zA-Z_\\\\]+)/', $doc, $m)) {
            $t = strtolower($m[1]);
            $map = [
                'int' => 'integer', 'integer' => 'integer',
                'bool' => 'boolean', 'boolean' => 'boolean',
                'float' => 'number', 'double' => 'number', 'number' => 'number',
                'array' => 'array', 'string' => 'string',
            ];
            if (isset($map[$t])) {
                return $map[$t];
            }
        }
        return 'string';
    }

    /** Duck-type a validation constraint: any attribute exposing rule(): array. */
    private function ruleOf(\ReflectionAttribute $a)
    {
        try {
            $inst = $a->newInstance();
        } catch (\Throwable $e) {
            return [];
        }
        return method_exists($inst, 'rule') ? $inst->rule() : [];
    }

    private function shortName($class)
    {
        $parts = explode('\\', $class);
        return end($parts);
    }

    private function joinPath($base, $path)
    {
        $base = rtrim($base, '/');
        $path = '/' . ltrim($path, '/');
        $full = $base . ($path === '/' ? '' : $path);
        if ($base !== '' && $path === '/') {
            $full = $base;
        }
        return $full === '' ? '/' : $full;
    }
}
