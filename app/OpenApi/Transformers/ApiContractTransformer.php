<?php

namespace App\OpenApi\Transformers;

use App\Support\HardwareAuditChange;
use Dedoc\Scramble\Contracts\DocumentTransformer;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\Components;
use Dedoc\Scramble\Support\Generator\Header;
use Dedoc\Scramble\Support\Generator\MediaType;
use Dedoc\Scramble\Support\Generator\MissingValue;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\RequestBodyObject;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Server;
use Dedoc\Scramble\Support\Generator\Tag;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\BooleanType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\NumberType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\Types\Type;
use Illuminate\Routing\Route;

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

    /**
     * Paginated/windowed query parameters Scramble cannot infer because the
     * controller validates them in a second `validate()` call or a private
     * helper (`months()`, `days()`), not in the action's first validation
     * block. The defaults and caps below are copied from the controllers
     * (`HardwareController::index`, `HardwareAuditController::index`,
     * `HrStatsController::personnel`, `HrAnalyticsController`, `ReportController`).
     *
     * @var array<string, list<array{name: string, description: string, default: int, minimum: int, maximum: int}>>
     */
    private const DOCUMENTED_QUERY_PARAMETERS = [
        'hardware' => [
            ['name' => 'per_page', 'description' => 'Number of results per page (1-100). Defaults to 10.', 'default' => 10, 'minimum' => 1, 'maximum' => 100],
        ],
        'hardware/{hardware}/audits' => [
            ['name' => 'per_page', 'description' => 'Number of results per page (1-50). Defaults to 20.', 'default' => 20, 'minimum' => 1, 'maximum' => 50],
        ],
        'hr/personnel' => [
            ['name' => 'per_page', 'description' => 'Number of results per page (1-100). Defaults to 20.', 'default' => 20, 'minimum' => 1, 'maximum' => 100],
        ],
        'hr/analytics/headcount-trend' => [
            ['name' => 'months', 'description' => 'Number of monthly buckets, oldest first (1-24). Defaults to 12.', 'default' => 12, 'minimum' => 1, 'maximum' => 24],
        ],
        'hr/analytics/vacancy-trend' => [
            ['name' => 'months', 'description' => 'Number of monthly buckets, oldest first (1-24). Defaults to 12.', 'default' => 12, 'minimum' => 1, 'maximum' => 24],
        ],
        'reports/todos' => [
            ['name' => 'days', 'description' => 'Length of the by-day window in days (1-365). Defaults to 30.', 'default' => 30, 'minimum' => 1, 'maximum' => 365],
        ],
        'reports/tickets' => [
            ['name' => 'days', 'description' => 'Length of the by-day window in days (1-365). Defaults to 30.', 'default' => 30, 'minimum' => 1, 'maximum' => 365],
        ],
    ];

    /**
     * Laravel's own paginator reads `?page=` on every paginated endpoint; the
     * `per_page` caps mirror the controllers' `PerPage(...)` rule.
     *
     * @var array<string, int>
     */
    private const PAGINATED_PATHS = [
        'hardware' => 100,
        'hardware/{hardware}/audits' => 50,
        'hr/personnel' => 100,
        'persons' => 100,
        'tickets' => 100,
        'tickets/{ticket}/comments' => 100,
        'todos' => 100,
        'units' => 100,
        'notifications' => 100,
    ];

    /**
     * The allowlists from `HardwareController::index()` and
     * `PersonController::index()`.
     *
     * @var list<string>
     */
    private const HARDWARE_SORT_COLUMNS = [
        'id', 'n_code', 'pc_name', 'type', 'os', 'created_at', 'shutdown',
        'mark', 'ip_valid', 'ip_local', 'mac', 'cpu', 'ram', 'hdd',
    ];

    /**
     * @var list<string>
     */
    private const PERSON_SORT_COLUMNS = [
        'n_code', 'f_name', 'l_name', 'created_at', 'u_id', 's_id', 't_id', 'e_id', 'r_id',
    ];

    /**
     * The values `HardwareAuditController::getActionLabel()` and
     * `getSourceLabel()` know, in the order the controller labels them.
     *
     * @var list<string>
     */
    private const AUDIT_ACTIONS = [
        'created', 'updated', 'deleted', 'bulk_mark', 'bulk_delete', 'force_deleted', 'rollback',
    ];

    /**
     * @var list<string>
     */
    private const AUDIT_SOURCES = ['web', 'api', 'import', 'bulk'];

    /**
     * @var list<string>
     */
    private const GIS_BBOX_PATHS = [
        'gis/units', 'gis/hardware', 'gis/tickets', 'gis/stats', 'gis/clusters', 'gis/disease-map',
    ];

    /**
     * @var list<string>
     */
    private const NUMERIC_PATH_PARAMETERS = [
        'unit', 'hardware', 'audit', 'ticket', 'comment', 'todo', 'attachment', 'unitId',
    ];

    /**
     * @var list<string>
     */
    private const N_CODE_PATH_PARAMETERS = ['person', 'n_code'];

    /**
     * @var list<string>
     */
    private const HARDWARE_NULLABLE_FIELDS = [
        'type', 'os', 'ip_valid', 'ip_local', 'mac', 'net_type', 'switch',
        'port', 'vlan', 'motherboard', 'cpu', 'ram', 'hdd', 'comments',
    ];

    /**
     * @var list<string>
     */
    private const GIS_HARDWARE_NULLABLE_FIELDS = ['type', 'os', 'cpu', 'ram', 'hdd'];

    /**
     * Request-body date fields validated with Laravel's `date` rule; Scramble
     * does not infer the `date` format from it and defaults to `date-time`.
     *
     * @var array<string, array<string, list<string>>>
     */
    private const REQUEST_DATE_FIELDS = [
        'post hardware' => ['application/json' => ['clean_at']],
        'put hardware/{hardware}' => ['application/json' => ['clean_at']],
        'post tickets' => ['multipart/form-data' => ['deadline']],
        'put tickets/{ticket}' => ['application/json' => ['deadline']],
        'post todos' => ['application/json' => ['start_at', 'end_at']],
        'put todos/{todo}' => ['application/json' => ['start_at', 'end_at']],
    ];

    /**
     * Operations whose route is a closure rather than a controller action, so
     * Scramble has no controller class to derive a tag from and leaves them
     * untagged. They form the authentication surface of the API.
     *
     * @var list<string>
     */
    private const AUTH_OPERATIONS = [
        'post login',
        'get user',
        'get me',
        'post logout',
        'post token/refresh',
    ];

    /**
     * Operations that can answer 422 with a domain state conflict — the body
     * is `{message}` only, with no `errors` map — instead of (or in addition
     * to) a Laravel field-validation failure. Wiring is explicit per operation
     * so the 422 shape can never be guessed from the presence of input:
     *
     * - with input (body/query): both variants are possible → `UnprocessableContent`;
     * - without input: `DomainError`, unless Scramble already inferred a
     *   message-only schema from the controller's own return statements.
     *
     * PATCH clones inherit their PUT operation's 422 after decoration.
     *
     * @var list<string>
     */
    private const DOMAIN_422_OPERATIONS = [
        'post hardware',
        'put hardware/{hardware}',
        'post hardware/{hardware}/audits/{audit}/rollback',
        'post hardware/audits/{audit}/restore-record',
        'post tickets/{ticket}/attachments',
        'put tickets/{ticket}',
        'delete tickets/{ticket}',
        'post tickets/{ticket}/assign',
        'post tickets/{ticket}/accept',
        'post tickets/{ticket}/complete',
        'post tickets/{ticket}/reject',
        'post tickets/{ticket}/forward',
        'post tickets/{ticket}/comments',
        'put tickets/{ticket}/comments/{comment}',
        'delete tickets/{ticket}/comments/{comment}',
        'post tickets/{ticket}/comments/{comment}/react',
        'delete tickets/{ticket}/comments/{comment}/react',
        'post units',
        'put units/{unit}',
        'delete units/{unit}',
        'delete persons/{person}',
        'put todos/{todo}',
        'post todos/{todo}/toggle-complete',
    ];

    /**
     * Create endpoints that answer 201 but Scramble documents as 200 because a
     * `@response` docblock (or a streamed/transactional return) hides the
     * status code. The other five creates already document 201.
     *
     * @var list<string>
     */
    private const CREATED_OPERATIONS = [
        'post tickets',
        'post tickets/{ticket}/attachments',
    ];

    /**
     * Bulk operations whose second validation block (`ids.*` with
     * `StrictInteger|exists`, and `mark` required on bulk-mark) is invisible
     * to Scramble: it documents `ids` as `string[]` and omits `mark`.
     *
     * @var list<string>
     */
    private const BULK_OPERATIONS = [
        'hardware/bulk-mark',
        'hardware/bulk-delete',
    ];

    public function handle(OpenApi $document, OpenApiContext $context): void
    {
        $components = $document->components;

        $this->registerComponents($components);
        $this->pinTicketCommentSchema($components);
        $this->documentComponentHeaders($components);

        // The server URL must not bake a developer's APP_URL into the committed
        // file: the drift check in CI would then fail on every machine.
        $document->servers = [new Server('/api')];

        foreach ($document->paths as $path) {
            foreach ($path->operations as $operation) {
                $this->decorateOperation($operation, $path->path, $components);
            }
        }

        // `Route::match(['put', 'patch'], …)` produces one Scramble operation
        // (PUT). Both verbs are real routes with the same body and semantics,
        // so the contract must expose both.
        $this->documentPatchOperations($document);

        // The raw model schemas are replaced by the projected response
        // schemas below; drop them so no unreachable schema lingers.
        foreach (['Disease', 'Person', 'Unit'] as $rawSchema) {
            if ($components->hasSchema($rawSchema)) {
                $components->removeSchema($rawSchema);
            }
        }

        // After the loops above: they may add operation tags (the auth
        // surface), which the document-level tag list has to include.
        $this->registerDocumentTags($document);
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

        $domainError = (new ObjectType)
            ->addProperty('message', $this->string('Human-readable error message explaining why the resource state refused the request.'))
            ->setRequired(['message']);
        $components->addSchema('DomainError', Schema::fromType($domainError));
        $domainRef = $components->getSchemaReference('DomainError');

        $components->responses['DomainError'] = Response::make(422)
            ->setDescription('Domain state conflict — the request was valid but the resource state refused it (closed ticket, stale audit, missing relation, …). The body is `{message}` only: there is no `errors` map.')
            ->setContent('application/json', $domainRef);

        $components->responses['UnprocessableContent'] = Response::make(422)
            ->setDescription('Unprocessable — either field validation failed (`errors` map present) or the resource state refused the request (`message` only). Check for `errors` before branching on field messages.')
            ->setContent('application/json', Schema::fromType(
                (new AnyOf)->setItems([$validationRef, $domainRef])
            ));

        $components->responses['ServiceUnavailable'] = Response::make(503)
            ->setDescription('Service unavailable — the upstream Zabbix server or its cache did not answer, or returned an unexpected reply. Retry later.')
            ->setContent('application/json', $errorRef);

        $this->registerProjectedSchemas($components);
    }

    /**
     * Projected response schemas for the surfaces whose payload is an explicit
     * controller allowlist (not the raw model): Scramble only sees the model
     * class and would require columns the endpoint never returns.
     */
    private function registerProjectedSchemas(Components $components): void
    {
        $disease = (new ObjectType)
            ->addProperty('id', new IntegerType)
            ->addProperty('name_fa', new StringType)
            ->addProperty('slug', new StringType)
            ->setRequired(['id', 'name_fa', 'slug']);
        $components->addSchema('DiseaseSummary', Schema::fromType($disease));

        $components->addSchema('PersonSummary', Schema::fromType($this->personSummaryType()));
        $components->addSchema('PersonProfile', Schema::fromType($this->personProfileType()));
        $components->addSchema('UnitSummary', Schema::fromType($this->unitSummaryType()));
    }

    /**
     * `GET /hr/personnel*` payload: SUMMARY_COLUMNS, with the PII columns
     * declared as optional because they are present only for
     * `kargozini|manage_personnel` readers (#1802), plus the eager-loaded
     * relations.
     */
    private function personSummaryType(): ObjectType
    {
        $type = new ObjectType;

        $type->addProperty('id', new IntegerType);
        $type->addProperty('n_code', new StringType);
        $type->addProperty('f_name', new StringType);
        $type->addProperty('l_name', new StringType);
        $type->addProperty('u_id', (new IntegerType)->nullable(true));
        $type->addProperty('s_id', new IntegerType);
        $type->addProperty('t_id', new IntegerType);
        $type->addProperty('e_id', new IntegerType);
        $type->addProperty('r_id', new IntegerType);
        $type->addProperty('status', new StringType);
        $type->addProperty('created_at', $this->nullableDateTime());
        $type->addProperty('updated_at', $this->nullableDateTime());
        $type->addProperty('phone', (new StringType)->nullable(true));
        $type->addProperty('birth_date', $this->nullableDateTime());
        $type->addProperty('hire_date', $this->nullableDateTime());

        foreach (['unit', 'semat', 'tahsil', 'estekhdam', 'radif'] as $relation) {
            $type->addProperty($relation, $this->relationObject());
        }

        $type->setRequired([
            'id', 'n_code', 'f_name', 'l_name', 'u_id', 's_id', 't_id', 'e_id', 'r_id',
            'status', 'created_at', 'updated_at',
        ]);

        return $type;
    }

    /**
     * `PersonController::PERSON_COLUMNS` payload (index/show/update/store):
     * the allowlist excludes the generated `*_folded` columns (#1880).
     * `status`, `phone`, `birth_date` and `hire_date` are optional because
     * `store()` returns the un-refreshed `create($validated)` model (DB
     * defaults and unvalidated columns are absent); `u_id` is nullable.
     */
    private function personProfileType(): ObjectType
    {
        $type = new ObjectType;

        $type->addProperty('id', new IntegerType);
        $type->addProperty('n_code', new StringType);
        $type->addProperty('f_name', new StringType);
        $type->addProperty('l_name', new StringType);
        $type->addProperty('t_id', new IntegerType);
        $type->addProperty('e_id', new IntegerType);
        $type->addProperty('s_id', new IntegerType);
        $type->addProperty('r_id', new IntegerType);
        $type->addProperty('u_id', (new IntegerType)->nullable(true));
        $type->addProperty('phone', (new StringType)->nullable(true));
        $type->addProperty('birth_date', $this->nullableDateTime());
        $type->addProperty('hire_date', $this->nullableDateTime());
        $type->addProperty('status', new StringType);
        $type->addProperty('created_at', $this->nullableDateTime());
        $type->addProperty('updated_at', $this->nullableDateTime());

        foreach (['unit', 'semat', 'tahsil', 'estekhdam', 'radif'] as $relation) {
            $type->addProperty($relation, $this->relationObject());
        }

        $type->setRequired([
            'id', 'n_code', 'f_name', 'l_name', 't_id', 'e_id', 's_id', 'r_id', 'u_id',
            'created_at', 'updated_at',
        ]);

        return $type;
    }

    /**
     * `UnitController::UNIT_COLUMNS` payload: `geom` and `name_folded` are
     * deliberately excluded (#1880/#1954). `store()` returns the un-refreshed
     * `create($validated)` model, so DB-default columns (`boundary_id`,
     * `is_active`, `can_receive_tickets`) and unsubmitted nullable columns are
     * optional; `unitType`/`region`/`parent` are declared as optional
     * relations.
     */
    private function unitSummaryType(): ObjectType
    {
        $type = new ObjectType;

        $type->addProperty('id', new IntegerType);
        $type->addProperty('region_id', (new IntegerType)->nullable(true));
        $type->addProperty('parent_id', (new IntegerType)->nullable(true));
        $type->addProperty('name', new StringType);
        $type->addProperty('unit_type_id', (new IntegerType)->nullable(true));
        $type->addProperty('lat', (new NumberType)->nullable(true));
        $type->addProperty('lng', (new NumberType)->nullable(true));
        $type->addProperty('description', (new StringType)->nullable(true));
        $type->addProperty('boundary_id', (new IntegerType)->nullable(true));
        $type->addProperty('is_active', new BooleanType);
        $type->addProperty('can_receive_tickets', new BooleanType);
        $type->addProperty('created_at', $this->nullableDateTime());
        $type->addProperty('updated_at', $this->nullableDateTime());

        foreach (['unitType', 'region', 'parent'] as $relation) {
            $type->addProperty($relation, $this->relationObject());
        }

        $type->setRequired(['id', 'name', 'unit_type_id', 'created_at', 'updated_at']);

        return $type;
    }

    /**
     * Eager-loaded relation object (`{id, name}`). Nullable because the FK is
     * nullable or the relation is simply not loaded on some surfaces; the
     * inner fields are nullable too for the HR list's LEFT JOIN shape.
     */
    private function relationObject(): ObjectType
    {
        $relation = new ObjectType;
        $relation->addProperty('id', (new IntegerType)->nullable(true));
        $relation->addProperty('name', (new StringType)->nullable(true));
        $relation->setRequired(['id', 'name']);
        $relation->nullable(true);

        return $relation;
    }

    private function nullableDateTime(): StringType
    {
        $type = new StringType;
        $type->format('date-time');
        $type->nullable(true);

        return $type;
    }

    private function registerDocumentTags(OpenApi $document): void
    {
        $existing = [];
        foreach ($document->tags as $tag) {
            $existing[$tag->name] = true;
        }

        if (! isset($existing['Auth'])) {
            $document->tags[] = new Tag('Auth', 'Authentication and self-scoped session endpoints.');
            $existing['Auth'] = true;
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
        $this->promoteCreatedResponse($operation, $path);
        $this->restrictGisQueryParameters($operation, $path);
        $this->documentQueryParameters($operation, $path);
        $this->pinBulkOperationBodies($operation, $path);

        /** @var array<string, Response|Reference> $responses */
        $responses = [];
        $existing422 = null;
        foreach ($operation->responses ?? [] as $response) {
            if ($response instanceof Response && $response->code !== null) {
                if ($response->code === 422) {
                    $existing422 = $response;
                }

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

        // 422 wiring is explicit for domain conflicts (DOMAIN_422_OPERATIONS)
        // and otherwise follows the validated input Scramble can see. The
        // query parameters above are documented before this decision, so the
        // windowed endpoints (`months`, `days`) get their 422 too.
        $operationKey = $operation->method.' '.ltrim($path, '/');
        $acceptsInput = $this->acceptsInput($operation);

        if (in_array($operationKey, self::DOMAIN_422_OPERATIONS, true)) {
            if ($acceptsInput) {
                $responses['422'] = new Reference('responses', 'UnprocessableContent', $components);
            } elseif (! $this->hasInlineMessageOnly422($existing422)) {
                $responses['422'] = new Reference('responses', 'DomainError', $components);
            }
        } elseif ($acceptsInput) {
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

        $key = ltrim($path, '/');

        $this->documentBinaryDownloads($operation, $path);
        $this->pinZabbixItemIdSchemas($operation, $path);
        $this->pinLoginAbilitiesSchema($operation, $path);
        $this->repointProjectedSchemas($operation, $path, $components);
        $this->pinPaginationParameters($operation, $key);
        $this->pinQueryParameterSemantics($operation, $key);
        $this->pinRequestDateFormats($operation, $key);
        $this->pinPathParameterConstraints($operation, $key);
        $this->pinResponseShapes($operation, $key);
        $this->documentConditionalRequestParameter($operation, $key);
        $this->documentResponseHeaders($operation, $key);
        $this->tagAuthenticationOperation($operation, $path);
    }

    /**
     * Move the documented 200 response of the two creates that return 201 to
     * the 201 slot. Runs before the response map is built so 200 disappears.
     */
    private function promoteCreatedResponse(Operation $operation, string $path): void
    {
        if (! in_array($operation->method.' '.ltrim($path, '/'), self::CREATED_OPERATIONS, true)) {
            return;
        }

        foreach ($operation->responses ?? [] as $response) {
            if ($response instanceof Response && $response->code === 200) {
                $response->setCode(201);
            }
        }
    }

    /**
     * Replace the inferred bulk request bodies with the schema the second
     * validation block actually enforces (`ids: integer[]`, `mark: boolean`
     * required on bulk-mark).
     */
    private function pinBulkOperationBodies(Operation $operation, string $path): void
    {
        $key = ltrim($path, '/');

        if ($operation->method !== 'post'
            || ! in_array($key, self::BULK_OPERATIONS, true)
            || ! $operation->requestBodyObject instanceof RequestBodyObject) {
            return;
        }

        $ids = new ArrayType;
        $ids->setItems(new IntegerType);
        $ids->setMin(1);
        $ids->setMax(500);
        $ids->setDescription('Hardware record ids (1-500 distinct ids).');

        $object = (new ObjectType)->addProperty('ids', $ids);
        $required = ['ids'];

        if ($key === 'hardware/bulk-mark') {
            $object->addProperty('mark', new BooleanType);
            $required[] = 'mark';
        }

        $object->setRequired($required);

        $operation->requestBodyObject->content = [];
        $operation->requestBodyObject->setContent('application/json', Schema::fromType($object));
    }

    /**
     * True when the existing 422 response is already an accurate message-only
     * schema inferred from the controller (no `errors` requirement).
     */
    private function hasInlineMessageOnly422(Response|Reference|null $response): bool
    {
        if (! $response instanceof Response) {
            return false;
        }

        $schema = $response->getContent('application/json');

        if (! $schema instanceof Schema) {
            return false;
        }

        $type = $schema->type;

        if ($type instanceof ObjectType) {
            return $type->required === ['message'] && ! isset($type->properties['errors']);
        }

        if ($type instanceof AnyOf) {
            foreach ($type->items as $item) {
                if (! $item instanceof ObjectType
                    || ! isset($item->properties['message'])
                    || isset($item->properties['errors'])) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Point the projected-response surfaces at their dedicated component
     * schema instead of the raw model Scramble inferred.
     */
    private function repointProjectedSchemas(Operation $operation, string $path, Components $components): void
    {
        $normalized = ltrim($path, '/');

        $map = match (true) {
            $normalized === 'gis/diseases' => ['Disease' => 'DiseaseSummary'],
            $normalized === 'hr/personnel', $normalized === 'hr/personnel/{n_code}' => ['Person' => 'PersonSummary'],
            $normalized === 'persons', $normalized === 'persons/{person}' => ['Person' => 'PersonProfile'],
            $normalized === 'units', $normalized === 'units/{unit}' => ['Unit' => 'UnitSummary'],
            default => [],
        };

        if ($map === []) {
            return;
        }

        foreach ($operation->responses ?? [] as $response) {
            if (! $response instanceof Response) {
                continue;
            }

            foreach (array_keys($response->content) as $mediaType) {
                $schema = $response->getContent($mediaType);

                if ($schema instanceof Schema) {
                    $schema->type = $this->replaceSchemaReferences($schema->type, $map, $components);

                    // The HR personnel list inferred `data: object[]`; the
                    // rows are the same projected summary as the detail.
                    if ($normalized === 'hr/personnel' && $operation->method === 'get') {
                        $this->repointPersonnelList($schema, $components);
                    }
                }
            }
        }
    }

    private function repointPersonnelList(Schema $schema, Components $components): void
    {
        if (! $schema->type instanceof ObjectType) {
            return;
        }

        $data = $schema->type->properties['data'] ?? null;

        if ($data instanceof ArrayType) {
            $data->setItems($components->getSchemaReference('PersonSummary'));
        }
    }

    /**
     * @param  array<string, string>  $map
     */
    private function replaceSchemaReferences(Type $type, array $map, Components $components): Type
    {
        if ($type instanceof Reference) {
            $name = $type->shortName ?: $type->fullName;

            if ($name !== null && isset($map[$name])) {
                return $components->getSchemaReference($map[$name]);
            }

            return $type;
        }

        if ($type instanceof ObjectType) {
            foreach ($type->properties as $name => $property) {
                $type->properties[$name] = $this->replaceSchemaReferences($property, $map, $components);
            }

            return $type;
        }

        if ($type instanceof ArrayType) {
            $type->items = $this->replaceSchemaReferences($type->items, $map, $components);

            foreach ($type->prefixItems as $index => $item) {
                $type->prefixItems[$index] = $this->replaceSchemaReferences($item, $map, $components);
            }

            return $type;
        }

        if ($type instanceof AnyOf) {
            $type->items = array_map(
                fn (Type $item): Type => $this->replaceSchemaReferences($item, $map, $components),
                $type->items,
            );

            return $type;
        }

        return $type;
    }

    /**
     * Add the pagination/window parameters the controller validates outside
     * the action's first validation block (see DOCUMENTED_QUERY_PARAMETERS).
     * Never overwrites a parameter Scramble or another transformer already
     * documented.
     */
    private function documentQueryParameters(Operation $operation, string $path): void
    {
        if ($operation->method !== 'get') {
            return;
        }

        $definitions = self::DOCUMENTED_QUERY_PARAMETERS[ltrim($path, '/')] ?? [];

        if ($definitions === []) {
            return;
        }

        $documented = [];
        foreach ($operation->parameters as $parameter) {
            if ($parameter instanceof Parameter && $parameter->in === 'query') {
                $documented[$parameter->name] = true;
            }
        }

        foreach ($definitions as $definition) {
            if (isset($documented[$definition['name']])) {
                continue;
            }

            $type = new IntegerType;
            $type->default($definition['default']);
            $type->setMin($definition['minimum']);
            $type->setMax($definition['maximum']);

            $operation->addParameters([
                Parameter::make($definition['name'], 'query')
                    ->description($definition['description'])
                    ->setSchema(Schema::fromType($type)),
            ]);
        }
    }

    /**
     * The paginator reads `?page=` on every Laravel-paginated endpoint and every
     * `per_page` is capped by `PerPage(...)` in the controller.
     */
    private function pinPaginationParameters(Operation $operation, string $key): void
    {
        if ($operation->method !== 'get') {
            return;
        }

        $maxPerPage = self::PAGINATED_PATHS[$key] ?? null;

        if ($maxPerPage === null) {
            return;
        }

        foreach ($this->queryParameters($operation, 'per_page') as $parameter) {
            $schema = $parameter->schema;
            $type = $schema instanceof Schema ? $schema->type : null;

            if ($type instanceof IntegerType) {
                $type->setMin(1)->setMax($maxPerPage);
            } elseif ($type instanceof NumberType) {
                $type->type = 'integer';
                $type->setMin(1)->setMax($maxPerPage);
            } else {
                $replacement = (new IntegerType)->setMin(1)->setMax($maxPerPage);

                if ($type instanceof Type && ! $type->default instanceof MissingValue) {
                    $replacement->default($type->default);
                }

                $parameter->setSchema(Schema::fromType($replacement));
                $type = $replacement;
            }

            if ($parameter->description === '') {
                $default = $type instanceof Type && ! $type->default instanceof MissingValue ? $type->default : null;
                $parameter->description = 'Number of results per page (1-'.$maxPerPage.')'
                    .(is_int($default) ? ". Defaults to {$default}." : '.');
            }
        }

        if ($this->queryParameters($operation, 'page') !== []) {
            return;
        }

        $page = new IntegerType;
        $page->default(1);
        $page->setMin(1);

        $operation->addParameters([
            Parameter::make('page', 'query')
                ->description('Page number to return (1-based). Defaults to 1.')
                ->setSchema(Schema::fromType($page)),
        ]);
    }

    /**
     * Query parameter types, defaults, enums, bounds and descriptions that the
     * controller/rules apply but Scramble cannot infer (or infers loosely).
     */
    private function pinQueryParameterSemantics(Operation $operation, string $key): void
    {
        if ($operation->method !== 'get') {
            return;
        }

        if ($key === 'hr/org-chart/expandable') {
            foreach ($this->queryParameters($operation, 'initial_limit') as $parameter) {
                $type = new IntegerType;
                $type->default(20)->setMin(1)->setMax(100);
                $parameter->setSchema(Schema::fromType($type));

                if ($parameter->description === '') {
                    $parameter->description = 'Maximum number of root units returned initially (1-100). Defaults to 20.';
                }
            }
        }

        if ($key === 'todos') {
            foreach ($this->queryParameters($operation, 'is_completed') as $parameter) {
                $schema = $parameter->schema;
                $type = $schema instanceof Schema ? $schema->type : null;

                if ($type instanceof BooleanType) {
                    // Omitted means "no filter"; never document it as false.
                    $type->default = new MissingValue;
                    $type->nullable = false;
                } else {
                    $parameter->setSchema(Schema::fromType(new BooleanType));
                }

                if ($parameter->description === '') {
                    $parameter->description = 'Filter by completion state. Omit to return both completed and open todos.';
                }
            }

            foreach (['month' => [1, 12], 'year' => [1, 9999]] as $name => [$min, $max]) {
                foreach ($this->queryParameters($operation, $name) as $parameter) {
                    $schema = $parameter->schema;
                    $type = $schema instanceof Schema ? $schema->type : null;

                    if ($type instanceof NumberType) {
                        $type->type = 'integer';
                        $type->nullable = true;
                        $type->setMin($min)->setMax($max);
                    } else {
                        $replacement = new IntegerType;
                        $replacement->nullable = true;
                        $replacement->setMin($min)->setMax($max);
                        $parameter->setSchema(Schema::fromType($replacement));
                    }
                }
            }

            foreach ($this->queryParameters($operation, 'date') as $parameter) {
                $this->setTypeFormat($parameter, 'date');
            }
        }

        if ($key === 'gis/clusters') {
            foreach ($this->queryParameters($operation, 'zoom') as $parameter) {
                $this->setIntegerBoundsAndDefault($parameter, 0, 22, 10);
            }
        }

        if ($key === 'gis/disease-map') {
            foreach ($this->queryParameters($operation, 'zoom') as $parameter) {
                $this->setIntegerBoundsAndDefault($parameter, 0, 22, 0);
            }
        }

        if ($key === 'zabbix/traffic') {
            foreach ($this->queryParameters($operation, 'duration') as $parameter) {
                $this->setIntegerBoundsAndDefault($parameter, 60, 86400, 3600);

                // #2471: the runtime allowlist is the seven widget presets
                // union active devices' `initial_duration` values (DB-driven);
                // Rule::in would otherwise reflect a DB-dependent enum into
                // the committed contract (empty in CI, seeded locally). Pin
                // the DB-independent shape and describe the set in prose.
                $schema = $parameter->schema;
                if ($schema instanceof Schema) {
                    $schema->type->enum([]);
                }
                $parameter->description = 'Traffic window in seconds. Allowed values are the widget presets (1800, 3600, 7200, 14400, 21600, 43200, 86400) plus any active device\'s configured `initial_duration` within 60-86400. Defaults to 3600.';
            }
        }

        if ($key === 'notifications') {
            foreach ($this->queryParameters($operation, 'cursor') as $parameter) {
                $schema = $parameter->schema;
                $type = $schema instanceof Schema ? $schema->type : null;

                if ($type instanceof IntegerType) {
                    $type->setMin(1);
                } elseif ($type instanceof NumberType) {
                    $type->type = 'integer';
                    $type->setMin(1);
                } else {
                    $replacement = new IntegerType;
                    $replacement->setMin(1);
                    $parameter->setSchema(Schema::fromType($replacement));
                }
            }
        }

        if ($key === 'hardware') {
            $this->setStringEnumAndDefault($operation, 'sort_by', self::HARDWARE_SORT_COLUMNS, 'id');
            $this->setStringEnumAndDefault($operation, 'sort_dir', ['asc', 'desc'], 'desc');
        }

        if ($key === 'persons') {
            $this->setStringEnumAndDefault($operation, 'sort_by', self::PERSON_SORT_COLUMNS, 'n_code');
            $this->setStringEnumAndDefault($operation, 'sort_dir', ['asc', 'desc'], 'asc');
        }

        if (in_array($key, ['hardware/{hardware}/audits', 'hardware/{hardware}/audits/export'], true)) {
            foreach (['date_from', 'date_to'] as $name) {
                foreach ($this->queryParameters($operation, $name) as $parameter) {
                    $this->setTypeFormat($parameter, 'date');
                }
            }

            $this->setStringEnumIfPresent($operation, 'action', self::AUDIT_ACTIONS);
            $this->setStringEnumIfPresent($operation, 'source', self::AUDIT_SOURCES);
            $this->setStringEnumIfPresent($operation, 'field', HardwareAuditChange::AUDITED_FIELDS);
        }

        if (in_array($key, self::GIS_BBOX_PATHS, true)) {
            foreach ($this->queryParameters($operation, 'bbox') as $parameter) {
                $parameter->description = 'Bounding box filter as `minLon,minLat,maxLon,maxLat` in WGS84 degrees '
                    .'(longitude -180..180, latitude -90..90; requires minLon < maxLon).';
            }
        }
    }

    /**
     * Pin request-body date fields to `format: date` (validated with Laravel's
     * `date` rule). Runs for PUT before PATCH is cloned from it.
     */
    private function pinRequestDateFormats(Operation $operation, string $key): void
    {
        $mediaFields = self::REQUEST_DATE_FIELDS[$operation->method.' '.$key] ?? null;

        if ($mediaFields === null) {
            return;
        }

        $body = $operation->requestBodyObject;

        if (! $body instanceof RequestBodyObject) {
            return;
        }

        foreach ($mediaFields as $media => $fields) {
            if (! array_key_exists($media, $body->content)) {
                continue;
            }

            $content = $body->getContent($media);

            if (! $content instanceof MediaType || ! $content->schema instanceof Schema) {
                continue;
            }

            $schema = $content->schema->type;

            if (! $schema instanceof ObjectType) {
                continue;
            }

            foreach ($fields as $field) {
                $property = $schema->properties[$field] ?? null;

                if ($property instanceof Type) {
                    $property->format('date');
                }
            }
        }
    }

    /**
     * Numeric route parameters are constrained by `->where(…, '[0-9]{1,18}')`,
     * `{person}`/`{n_code}` are 10-character national codes, and notification
     * ids are constrained by `whereUuid`.
     */
    private function pinPathParameterConstraints(Operation $operation, string $key): void
    {
        foreach ($operation->parameters as $parameter) {
            if (! $parameter instanceof Parameter || $parameter->in !== 'path') {
                continue;
            }

            $schema = $parameter->schema;

            if (! $schema instanceof Schema) {
                continue;
            }

            $type = $schema->type;

            if (in_array($parameter->name, self::NUMERIC_PATH_PARAMETERS, true)) {
                if ($type instanceof NumberType) {
                    $type->type = 'integer';
                    $type->pattern('^[0-9]{1,18}$');
                } else {
                    $parameter->setSchema(Schema::fromType((new IntegerType)->pattern('^[0-9]{1,18}$')));
                }
            } elseif (in_array($parameter->name, self::N_CODE_PATH_PARAMETERS, true)) {
                if ($type instanceof StringType) {
                    $type->setMin(10)->setMax(10);
                } else {
                    $parameter->setSchema(Schema::fromType((new StringType)->setMin(10)->setMax(10)));
                }
            } elseif ($parameter->name === 'id' && str_contains($key, 'notifications/')) {
                if ($type instanceof StringType) {
                    $type->format('uuid');
                } else {
                    $parameter->setSchema(Schema::fromType((new StringType)->format('uuid')));
                }
            }
        }
    }

    /**
     * Response-body shape corrections for values Scramble cannot infer from
     * the controller's array/JSON payloads.
     */
    private function pinResponseShapes(Operation $operation, string $key): void
    {
        if ($key === 'hardware' && $operation->method === 'get') {
            $response = $this->inlineResponse($operation, 200);
            $outer = $response ? $this->jsonObjectType($response) : null;
            $data = $outer?->properties['data'] ?? null;

            if ($data instanceof ArrayType && $data->items instanceof ObjectType) {
                $this->pinHardwareObject($data->items);
            }
        }

        if ($key === 'hardware' && $operation->method === 'post') {
            $response = $this->inlineResponse($operation, 201);
            $outer = $response ? $this->jsonObjectType($response) : null;
            $data = $outer?->properties['data'] ?? null;

            if ($data instanceof ObjectType) {
                $this->pinHardwareObject($data);
            }
        }

        if ($key === 'hardware/{hardware}' && in_array($operation->method, ['get', 'put'], true)) {
            $response = $this->inlineResponse($operation, 200);
            $outer = $response ? $this->jsonObjectType($response) : null;
            $data = $outer?->properties['data'] ?? null;

            if ($data instanceof ObjectType) {
                $this->pinHardwareObject($data);
            }
        }

        if ($key === 'gis/hardware' && $operation->method === 'get') {
            $response = $this->inlineResponse($operation, 200);
            $outer = $response ? $this->jsonObjectType($response) : null;
            $features = $outer?->properties['features'] ?? null;

            if ($features instanceof ArrayType && $features->items instanceof ObjectType) {
                $properties = $this->propertyObject($features->items, 'properties');

                if ($properties !== null) {
                    foreach (self::GIS_HARDWARE_NULLABLE_FIELDS as $field) {
                        $this->makeNullableString($properties, $field);
                    }

                    $unit = $this->propertyObject($properties, 'unit');

                    if ($unit !== null) {
                        $unit->addProperty('id', new IntegerType);
                    }
                }
            }
        }

        if ($key === 'hardware/{hardware}/audits' && $operation->method === 'get') {
            $response = $this->inlineResponse($operation, 200);
            $outer = $response ? $this->jsonObjectType($response) : null;
            $data = $outer?->properties['data'] ?? null;

            if ($data instanceof ArrayType && $data->items instanceof ObjectType) {
                // The list never includes `diff_summary`; only `show()` does.
                unset($data->items->properties['diff_summary']);
                $data->items->required = array_values(array_diff($data->items->required, ['diff_summary']));
            }
        }

        if ($key === 'hardware/{hardware}/audits/{audit}' && $operation->method === 'get') {
            $response = $this->inlineResponse($operation, 200);
            $outer = $response ? $this->jsonObjectType($response) : null;
            $data = $outer?->properties['data'] ?? null;

            if ($data instanceof ObjectType) {
                // Present only when the audit has changes.
                $data->required = array_values(array_diff($data->required, ['diff_summary']));
            }
        }

        if ($key === 'hardware/{hardware}/audits/{audit}/rollback' && $operation->method === 'post') {
            $response = $this->inlineResponse($operation, 200);
            $outer = $response ? $this->jsonObjectType($response) : null;
            $data = $outer?->properties['data'] ?? null;

            if ($data instanceof ObjectType) {
                $anyOf = new AnyOf;
                $anyOf->setItems([new StringType, new BooleanType]);
                $data->addProperty('restored_value', $anyOf);
            }
        }

        if ($key === 'units/{unit}' && $operation->method === 'delete') {
            $response = $this->inlineResponse($operation, 422);

            if ($response !== null && array_key_exists('application/json', $response->content)) {
                $schema = $response->getContent('application/json');

                if ($schema instanceof Schema) {
                    $branch = $this->findObjectWithProperty($schema->type, 'blockers');

                    if ($branch !== null) {
                        $blockers = (new ObjectType)->additionalProperties(new IntegerType);
                        $branch->addProperty('blockers', $blockers);
                    }
                }
            }
        }
    }

    private function documentConditionalRequestParameter(Operation $operation, string $key): void
    {
        if ($operation->method !== 'get' || $key !== 'notifications/unread-count') {
            return;
        }

        foreach ($operation->parameters as $parameter) {
            if ($parameter instanceof Parameter
                && $parameter->in === 'header'
                && $parameter->name === 'If-None-Match') {
                return;
            }
        }

        $operation->addParameters([
            Parameter::make('If-None-Match', 'header')
                ->description('Previously returned `ETag`. When it matches the current unread set, the endpoint answers 304 with no body.')
                ->setSchema(Schema::fromType(new StringType)),
        ]);
    }

    /**
     * Every inline response answers through the api middleware group, so it
     * always carries Cache-Control (and X-Request-Id where the middleware
     * returns the response). Extra headers are pinned per endpoint.
     */
    private function documentResponseHeaders(Operation $operation, string $key): void
    {
        foreach ($operation->responses ?? [] as $response) {
            if (! $response instanceof Response) {
                continue;
            }

            $response->addHeader('Cache-Control', $this->stringHeader(
                'Always `private, no-store, max-age=0` because API payloads are PII-bearing.'
            ));

            $code = (string) $response->code;

            if (str_starts_with($code, '2') || str_starts_with($code, '3')) {
                $response->addHeader('X-Request-Id', $this->stringHeader(
                    'Correlation id for this request, echoed in application logs.'
                ));
            }

            if ($code === '429') {
                $response->addHeader('Retry-After', $this->integerHeader('Seconds until the next request is allowed.'));
                $response->addHeader('X-RateLimit-Limit', $this->integerHeader('Maximum requests allowed in the current window.'));
                $response->addHeader('X-RateLimit-Remaining', $this->integerHeader('Requests remaining in the current window.'));
                $response->addHeader('X-RateLimit-Reset', $this->integerHeader('Unix timestamp when the rate limit window resets.'));
            }
        }

        if ($operation->method !== 'get') {
            return;
        }

        if ($key === 'notifications/unread-count') {
            foreach ([200, 304] as $code) {
                $response = $this->inlineResponse($operation, $code);

                if ($response === null) {
                    continue;
                }

                $response->addHeader('ETag', $this->stringHeader(
                    'Opaque validator derived from the caller\'s unread notification set.'
                ));
                $response->addHeader('Vary', $this->stringHeader(
                    'Always includes `Authorization` so per-caller caches stay separate.'
                ));
            }

            return;
        }

        if ($key === 'tickets/{ticket}/attachments/{attachment}') {
            $response = $this->inlineResponse($operation, 200);

            if ($response !== null) {
                $response->addHeader('Content-Disposition', $this->stringHeader(
                    '`inline` for jpg/jpeg/png/pdf, otherwise `attachment`.'
                ));
                $response->addHeader('X-Content-Type-Options', $this->stringHeader('Always `nosniff`.'));
                $response->addHeader('X-Frame-Options', $this->stringHeader('Always `DENY`.'));
            }

            return;
        }

        if ($key === 'hardware/{hardware}/audits/export') {
            $response = $this->inlineResponse($operation, 200);

            if ($response !== null) {
                $response->addHeader('Content-Disposition', $this->stringHeader(
                    'Attachment download with the generated export filename.'
                ));
            }
        }
    }

    private function documentComponentHeaders(Components $components): void
    {
        foreach ($components->responses as $response) {
            if (! $response instanceof Response) {
                continue;
            }

            $response->addHeader('Cache-Control', $this->stringHeader(
                'Always `private, no-store, max-age=0` because API payloads are PII-bearing.'
            ));
        }
    }

    private function pinTicketCommentSchema(Components $components): void
    {
        $schema = $components->schemas['TicketCommentResource'] ?? null;

        if (! $schema instanceof Schema || ! $schema->type instanceof ObjectType) {
            return;
        }

        $object = $schema->type;

        if (! array_key_exists('system_event', $object->properties)) {
            $object->addProperty('system_event', (new StringType)->nullable(true));
        } else {
            $this->makeNullableString($object, 'system_event');
        }

        $userId = $object->properties['user_id'] ?? null;

        if (! $userId instanceof IntegerType) {
            $object->addProperty('user_id', new IntegerType);
        }

        $object->addRequired(['system_event', 'user_id']);
    }

    private function pinHardwareObject(ObjectType $hardware): void
    {
        foreach (self::HARDWARE_NULLABLE_FIELDS as $field) {
            $this->makeNullableString($hardware, $field);
        }

        $person = $this->propertyObject($hardware, 'person');

        if ($person !== null) {
            $this->makeNullableString($person, 'unit');
        }
    }

    private function makeNullableString(ObjectType $object, string $field): void
    {
        $property = $object->properties[$field] ?? null;

        if ($property instanceof StringType) {
            $property->nullable = true;

            return;
        }

        if ($property instanceof Type) {
            $replacement = (new StringType)->nullable(true);
            $replacement->setDescription($property->description);
            $object->addProperty($field, $replacement);

            return;
        }

        $object->addProperty($field, (new StringType)->nullable(true));
    }

    private function propertyObject(ObjectType $object, string $name): ?ObjectType
    {
        $property = $object->properties[$name] ?? null;

        return $property instanceof ObjectType ? $property : null;
    }

    private function findObjectWithProperty(Type $type, string $property): ?ObjectType
    {
        if ($type instanceof ObjectType) {
            return array_key_exists($property, $type->properties) ? $type : null;
        }

        if ($type instanceof AnyOf) {
            foreach ($type->items as $item) {
                $found = $this->findObjectWithProperty($item, $property);

                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    private function inlineResponse(Operation $operation, int $code): ?Response
    {
        foreach ($operation->responses ?? [] as $response) {
            if ($response instanceof Response && (string) $response->code === (string) $code) {
                return $response;
            }
        }

        return null;
    }

    private function jsonObjectType(Response $response): ?ObjectType
    {
        if (! array_key_exists('application/json', $response->content)) {
            return null;
        }

        $schema = $response->getContent('application/json');

        if ($schema instanceof Schema && $schema->type instanceof ObjectType) {
            return $schema->type;
        }

        return null;
    }

    /**
     * @return list<Parameter>
     */
    private function queryParameters(Operation $operation, string $name): array
    {
        $matches = [];

        foreach ($operation->parameters as $parameter) {
            if ($parameter instanceof Parameter
                && $parameter->in === 'query'
                && $parameter->name === $name) {
                $matches[] = $parameter;
            }
        }

        return $matches;
    }

    private function setTypeFormat(Parameter $parameter, string $format): void
    {
        $schema = $parameter->schema;

        if ($schema instanceof Schema) {
            $schema->type->format($format);
        }
    }

    private function setIntegerBoundsAndDefault(Parameter $parameter, int $min, int $max, int $default): void
    {
        $schema = $parameter->schema;
        $type = $schema instanceof Schema ? $schema->type : null;

        if ($type instanceof NumberType) {
            $type->type = 'integer';
            $type->setMin($min)->setMax($max);
            $type->default = $default;

            return;
        }

        $replacement = new IntegerType;
        $replacement->setMin($min)->setMax($max)->default($default);
        $parameter->setSchema(Schema::fromType($replacement));
    }

    /**
     * @param  list<string>  $values
     */
    private function setStringEnumAndDefault(Operation $operation, string $name, array $values, string $default): void
    {
        foreach ($this->queryParameters($operation, $name) as $parameter) {
            $schema = $parameter->schema;
            $type = $schema instanceof Schema ? $schema->type : null;

            if (! $type instanceof StringType) {
                $type = new StringType;
                $parameter->setSchema(Schema::fromType($type));
            }

            $type->nullable = false;
            $type->enum($values);
            $type->default($default);
        }
    }

    /**
     * @param  list<string>  $values
     */
    private function setStringEnumIfPresent(Operation $operation, string $name, array $values): void
    {
        foreach ($this->queryParameters($operation, $name) as $parameter) {
            $schema = $parameter->schema;
            $type = $schema instanceof Schema ? $schema->type : null;

            if ($type instanceof StringType) {
                $type->enum($values);
            }
        }
    }

    private function stringHeader(string $description): Header
    {
        return (new Header)
            ->setDescription($description)
            ->setSchema(Schema::fromType(new StringType));
    }

    private function integerHeader(string $description): Header
    {
        return (new Header)
            ->setDescription($description)
            ->setSchema(Schema::fromType(new IntegerType));
    }

    /**
     * `Route::match(['put', 'patch'], …)` routes are real PATCH endpoints.
     * Scramble emits only the PUT operation for them, so clone it for PATCH
     * (same request body, parameters and responses) with a unique operationId.
     * The clone happens after decoration, so it inherits the error/access
     * contract.
     */
    private function documentPatchOperations(OpenApi $document): void
    {
        $routes = app('router')->getRoutes();

        foreach ($document->paths as $path) {
            if (isset($path->operations['patch'])) {
                continue;
            }

            $put = $path->operations['put'] ?? null;

            if (! $put instanceof Operation) {
                continue;
            }

            $uri = 'api/'.ltrim($path->path, '/');
            $route = collect($routes->getRoutes())->first(
                fn (Route $route): bool => $route->uri() === $uri
                    && in_array('PATCH', array_map('strtoupper', $route->methods()), true),
            );

            if ($route === null) {
                continue;
            }

            $patch = clone $put;
            $patch->setMethod('patch');
            $patch->setOperationId(($put->operationId ?? 'operation').'.patch');
            $patch->description = trim($patch->description."\n\nPATCH is accepted with the same body and semantics as PUT.");

            $path->addOperation($patch);
        }
    }

    /**
     * Closure-backed auth routes carry no controller, so Scramble leaves their
     * `tags` empty. Group them under the document's `Auth` tag.
     */
    private function tagAuthenticationOperation(Operation $operation, string $path): void
    {
        $key = $operation->method.' '.ltrim($path, '/');

        if (in_array($key, self::AUTH_OPERATIONS, true)) {
            $operation->setTags(['Auth']);
        }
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

            // #2325: the runtime returns an ISO-8601 string, or null when
            // `SANCTUM_TOKEN_EXPIRATION=0`; Scramble inferred `null`-only.
            $expiresAt = new StringType;
            $expiresAt->format('date-time');
            $expiresAt->nullable(true);
            $expiresAt->setDescription('Token expiry as an ISO-8601 UTC timestamp, or null when tokens do not expire.');

            $schema->type->addProperty('expires_at', $expiresAt);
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
