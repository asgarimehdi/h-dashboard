<?php

namespace App\OpenApi\Transformers;

use Dedoc\Scramble\Contracts\DocumentTransformer;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\Support\Generator\Components;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Server;
use Dedoc\Scramble\Support\Generator\Tag;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;

/**
 * Adds the parts of the API contract Scramble cannot infer from the code (#2142).
 *
 * Phase 1 is documentation-only (owner decision on #2142): the error format
 * documented here is what the controllers ALREADY return. No renderer or
 * exception handler is changed, because the Flutter client depends on the
 * current 401/403/422 bodies.
 *
 * - `ErrorResponse` / `ValidationError` schemas and the `Unauthorized`,
 *   `Forbidden`, `NotFound`, `ServiceUnavailable`, `ValidationError` response
 *   components.
 * - 401/403/404/422 wired onto every operation that can produce them, and 503
 *   onto the two Zabbix availability endpoints.
 * - Binary download responses for the two file endpoints Scramble cannot see
 *   through (`Excel::download`, streamed attachments).
 * - A relative `/api` server so the committed file is host-independent.
 */
final class ApiContractTransformer implements DocumentTransformer
{
    /**
     * The two endpoints backed by Zabbix: their item-id query parameter names,
     * and the set that can answer a failed upstream with the 503 envelope.
     *
     * @var array<string, list<string>>
     */
    private const ZABBIX_ENDPOINTS = [
        'zabbix/traffic' => ['out_item_id', 'in_item_id'],
        'zabbix/multi-latest' => ['item_ids', 'item_ids[]'],
    ];

    /**
     * The query parameters each GIS endpoint actually applies.
     *
     * Every GIS action type-hints the same `GisRequest`, so Scramble emits the
     * union of that request's validation rules on all of them. The controller
     * only reads a subset per action: `units`/`stats` filter by `bbox` only,
     * `hardware` adds `type`/`shutdown`/`mark`, `tickets` adds
     * `priority`/`status`, and `clusters` uses `zoom`+`bbox`. The shared request
     * keeps validating the union at runtime (unchanged); the documented
     * contract lists exactly the parameters that change the response.
     *
     * @var array<string, list<string>>
     */
    private const GIS_QUERY_PARAMETERS = [
        'gis/units' => ['bbox'],
        'gis/hardware' => ['bbox', 'type', 'shutdown', 'mark'],
        'gis/tickets' => ['bbox', 'priority', 'status'],
        'gis/stats' => ['bbox'],
        'gis/clusters' => ['bbox', 'zoom'],
    ];

    public function handle(OpenApi $document, OpenApiContext $context): void
    {
        $components = $document->components;

        $this->registerComponents($components);
        $this->registerDocumentTags($document);

        // The server URL must not bake a developer's APP_URL into the committed
        // file: the drift check in CI would then fail on every machine.
        $document->servers = [new Server('/api')];

        foreach ($document->paths as $path) {
            foreach ($path->operations as $operation) {
                $this->decorateOperation($operation, $path->path, $components);
            }
        }
    }

    private function registerComponents(Components $components): void
    {
        $fieldErrors = new ObjectType;
        $fieldErrors->setDescription('Validation errors keyed by field. Present only on 422 responses.');
        $fieldErrors->additionalProperties((new ArrayType)->setItems($this->string('One message for this field.')));

        $errors = (new ObjectType)
            ->addProperty('message', $this->string('Human-readable error message. Never parse this string; branch on the HTTP status and, for 422, on the `errors` keys.'))
            ->addProperty('errors', $fieldErrors)
            ->setRequired(['message']);

        $components->addSchema('ErrorResponse', Schema::fromType($errors));

        $requiredFieldErrors = new ObjectType;
        $requiredFieldErrors->setDescription('Validation errors keyed by field.');
        $requiredFieldErrors->additionalProperties((new ArrayType)->setItems($this->string('One message for this field.')));

        $validation = (new ObjectType)
            ->addProperty('message', $this->string('Human-readable error message.'))
            ->addProperty('errors', $requiredFieldErrors)
            ->setRequired(['message', 'errors']);

        $components->addSchema('ValidationError', Schema::fromType($validation));

        $errorRef = $components->getSchemaReference('ErrorResponse');
        $validationRef = $components->getSchemaReference('ValidationError');

        $components->responses['Unauthorized'] = Response::make(401)
            ->setDescription('Unauthenticated — the bearer token is missing, invalid or revoked.')
            ->setContent('application/json', $errorRef);

        $components->responses['Forbidden'] = Response::make(403)
            ->setDescription('Forbidden — the token abilities, role or permission do not allow this action.')
            ->setContent('application/json', $errorRef);

        $components->responses['NotFound'] = Response::make(404)
            ->setDescription('The addressed resource does not exist or is outside the caller\'s unit scope.')
            ->setContent('application/json', $errorRef);

        $components->responses['ValidationError'] = Response::make(422)
            ->setDescription('Validation failed. Inspect `errors.<field>`; the `message` text is not a stable contract.')
            ->setContent('application/json', $validationRef);

        $components->responses['ServiceUnavailable'] = Response::make(503)
            ->setDescription('Service unavailable — the upstream Zabbix server or its cache did not answer, or returned an unexpected reply. Retry later.')
            ->setContent('application/json', $errorRef);
    }

    private function registerDocumentTags(OpenApi $document): void
    {
        $existing = [];
        foreach ($document->tags as $tag) {
            $existing[$tag->name] = true;
        }

        foreach ($document->paths as $path) {
            foreach ($path->operations as $operation) {
                foreach ($operation->tags as $name) {
                    if (isset($existing[$name])) {
                        continue;
                    }

                    $document->tags[] = new Tag($name);
                    $existing[$name] = true;
                }
            }
        }
    }

    private function decorateOperation(Operation $operation, string $path, Components $components): void
    {
        /** @var array<string, Response|Reference> $responses */
        $responses = [];
        foreach ($operation->responses ?? [] as $response) {
            if ($response instanceof Response && $response->code !== null) {
                $responses[(string) $response->code] = $response;
            }
        }

        // Every route can fail authentication; `POST /api/login` produces its
        // own 401 ("Credentials not match") but the same envelope.
        $responses['401'] = new Reference('responses', 'Unauthorized', $components);

        $isPublic = $operation->security === [];
        if (! $isPublic) {
            $responses['403'] = new Reference('responses', 'Forbidden', $components);
        }

        if ($this->hasPathParameters($operation)) {
            $responses['404'] = new Reference('responses', 'NotFound', $components);
        }

        if ($this->acceptsInput($operation)) {
            $responses['422'] = new Reference('responses', 'ValidationError', $components);
        }

        // Both Zabbix-backed endpoints map any upstream failure to a 503 with
        // the `message` envelope. The response is built in the controller's
        // catch block, which Scramble cannot infer; only these two operations
        // can produce it.
        if ($operation->method === 'get'
            && isset(self::ZABBIX_ENDPOINTS[ltrim($path, '/')])) {
            $responses['503'] = new Reference('responses', 'ServiceUnavailable', $components);
        }

        // `GET /notifications/unread-count` answers a matching `If-None-Match`
        // with a bodyless 304 (Symfony's `isNotModified`); Scramble cannot infer
        // it from the controller. It belongs to this endpoint only — the
        // paginated `GET /notifications` list never replies 304.
        if ($operation->method === 'get' && ltrim($path, '/') === 'notifications/unread-count') {
            $responses['304'] = Response::make(304)
                ->setDescription('Not Modified — the `If-None-Match` validator still matches the caller\'s unread set, so no body is returned.');
        }

        $operation->responses = array_values($responses);

        $this->restrictGisQueryParameters($operation, $path);
        $this->documentBinaryDownloads($operation, $path);
        $this->pinZabbixItemIdSchemas($operation, $path);
        $this->pinLoginAbilitiesSchema($operation, $path);
    }

    /**
     * #2137 made `POST /login` return the caller's abilities next to the token.
     * Scramble infers that array from `getApiTokenAbilities()`, which builds it
     * at runtime, and serialises the shape it happened to see as a fixed
     * `prefixItems` tuple (e.g. `["reports:read","notifications:write"]`) —
     * wrong for every other user and a source of export drift between a seeded
     * local database and CI. Pin it to "array of strings"; the values are
     * per-user and documented by `/me` and the ability table.
     */
    private function pinLoginAbilitiesSchema(Operation $operation, string $path): void
    {
        if ($operation->method !== 'post' || ltrim($path, '/') !== 'login') {
            return;
        }

        foreach ($operation->responses ?? [] as $response) {
            if (! $response instanceof Response || $response->code !== 200) {
                continue;
            }

            $schema = $response->getContent('application/json');

            if (! $schema instanceof Schema || ! $schema->type instanceof ObjectType) {
                continue;
            }

            $abilities = new ArrayType;
            $abilities->setItems(new StringType);

            $schema->type->addProperty('abilities', $abilities);
        }
    }

    /**
     * The Zabbix item-id query parameters are validated with
     * `Rule::in(ZabbixDevice::registeredItemIds())`, i.e. against the *live*
     * registry. Scramble reflects that rule into an OpenAPI `enum`, so the
     * committed contract would embed whatever item IDs happen to be in the
     * database where the spec is generated — and `[""]` where the registry is
     * empty, as in CI. The runtime rule stays exactly as-is (fail-closed on an
     * empty registry); only the documented schema is pinned to "numeric
     * string" so a seeded local database and CI's empty registry export the
     * same bytes.
     */
    private function pinZabbixItemIdSchemas(Operation $operation, string $path): void
    {
        if ($operation->method !== 'get') {
            return;
        }

        $names = self::ZABBIX_ENDPOINTS[ltrim($path, '/')] ?? [];

        if ($names === []) {
            return;
        }

        foreach ($operation->parameters as $parameter) {
            if (! $parameter instanceof Parameter
                || $parameter->in !== 'query'
                || ! in_array($parameter->name, $names, true)) {
                continue;
            }

            $schema = $parameter->schema;
            if (! $schema instanceof Schema) {
                continue;
            }

            $type = $schema->type;
            if ($type instanceof ArrayType) {
                $type->items->enum([]);
            } else {
                $type->enum([]);
            }
        }
    }

    private function hasPathParameters(Operation $operation): bool
    {
        foreach ($operation->parameters as $parameter) {
            if ($parameter instanceof Parameter && $parameter->in === 'path') {
                return true;
            }
        }

        return false;
    }

    private function acceptsInput(Operation $operation): bool
    {
        if ($operation->requestBodyObject !== null) {
            return true;
        }

        foreach ($operation->parameters as $parameter) {
            if ($parameter instanceof Parameter && $parameter->in === 'query') {
                return true;
            }
        }

        return false;
    }

    /**
     * Drop the query parameters a GIS action validates but never applies.
     *
     * The allowed parameters keep the schema Scramble inferred from
     * `GisRequest` (`bbox`, `zoom`, …), so only the not-applied ones are
     * removed; runtime validation is untouched.
     */
    private function restrictGisQueryParameters(Operation $operation, string $path): void
    {
        if ($operation->method !== 'get') {
            return;
        }

        $allowed = self::GIS_QUERY_PARAMETERS[ltrim($path, '/')] ?? null;

        if ($allowed === null) {
            return;
        }

        $operation->parameters = array_values(array_filter(
            $operation->parameters,
            fn ($parameter): bool => ! $parameter instanceof Parameter
                || $parameter->in !== 'query'
                || in_array($parameter->name, $allowed, true),
        ));
    }

    /**
     * Both endpoints stream a file; Scramble has no return type to infer from.
     */
    private function documentBinaryDownloads(Operation $operation, string $path): void
    {
        if ($operation->method !== 'get') {
            return;
        }

        $path = ltrim($path, '/');

        if ($path === 'tickets/{ticket}/attachments/{attachment}') {
            $operation->responses = $this->withoutSuccessResponse($operation->responses ?? []);
            $operation->addResponse(
                Response::make(200)
                    ->setDescription('The attachment bytes. The concrete `Content-Type` comes from the stored file (image/jpeg, image/png, application/pdf, otherwise application/octet-stream).')
                    ->setContent('application/octet-stream', $this->binary()),
            );

            return;
        }

        if ($path === 'hardware/{hardware}/audits/export') {
            $operation->responses = $this->withoutSuccessResponse($operation->responses ?? []);
            $operation->addResponse(
                Response::make(200)
                    ->setDescription('Audit trail export. `?format=xlsx` (default) or `?format=csv`.')
                    ->setContent('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $this->binary())
                    ->setContent('text/csv', $this->binary()),
            );
        }
    }

    /**
     * @param  array<int, Response|Reference>  $responses
     * @return array<int, Response|Reference>
     */
    private function withoutSuccessResponse(array $responses): array
    {
        return array_values(array_filter(
            $responses,
            fn ($response): bool => ! ($response instanceof Response && $response->code === 200),
        ));
    }

    private function string(string $description): StringType
    {
        $type = new StringType;
        $type->setDescription($description);

        return $type;
    }

    private function binary(): Schema
    {
        $type = new StringType;
        $type->format('binary');

        return Schema::fromType($type);
    }
}
