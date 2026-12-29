<?php

namespace Tests\Feature;

use App\Http\Requests\Admin\ListActivityLogsRequest;
use App\Http\Requests\Admin\ListDictionaryItemsRequest;
use App\Http\Requests\Admin\ListDictionaryTypesRequest;
use App\Http\Requests\Admin\ListLoginLogsRequest;
use App\Http\Requests\Admin\ListSystemConfigsRequest;
use App\Support\ApiRouting;
use App\Support\FileUploadPolicy;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

class OpenApiDocsTest extends TestCase
{
    public function test_generated_openapi_document_contains_core_api_contracts(): void
    {
        $document = $this->openApiDocument();

        $this->assertSame('3.1.2', $document['openapi'] ?? null);
        $this->assertSame('Admin9 Admin API', $document['info']['title'] ?? null);
        $this->assertIsArray($document['paths'] ?? null);
        $this->assertIsArray($document['components'] ?? null);

        foreach ([
            ApiRouting::adminPath('/auth/login') => 'post',
            ApiRouting::adminPath('/auth/me') => 'get',
            ApiRouting::adminPath('/auth/password') => 'put',
            ApiRouting::adminPath('/menus/tree') => 'get',
            ApiRouting::adminPath('/users') => 'get',
            ApiRouting::adminPath('/members') => 'get',
            ApiRouting::adminPath('/users/{user}/password') => 'put',
            ApiRouting::adminPath('/roles') => 'get',
            ApiRouting::adminPath('/permissions') => 'get',
            ApiRouting::adminPath('/dictionary-types') => 'get',
            ApiRouting::adminPath('/system-configs') => 'get',
            ApiRouting::adminPath('/activity-logs') => 'get',
            ApiRouting::adminPath('/login-logs') => 'get',
        ] as $path => $method) {
            $this->assertArrayHasKey($path, $document['paths']);
            $this->assertArrayHasKey($method, $document['paths'][$path]);
        }
    }

    public function test_generated_client_document_contains_only_client_contracts(): void
    {
        $document = $this->openApiDocument('client');
        $this->assertSame('3.1.2', $document['openapi'] ?? null);
        $this->assertSame('Admin9 Client API', $document['info']['title'] ?? null);

        foreach (['login' => 'post', 'refresh' => 'post', 'me' => 'get', 'password' => 'put', 'logout' => 'post'] as $action => $method) {
            $this->assertSame('member.auth.'.$action.($action === 'password' ? '.update' : ''), $document['paths'][ApiRouting::path('/auth/'.$action)][$method]['operationId']);
        }
        foreach ($this->operationsById($document) as $operationId => $operation) {
            $this->assertFalse(str_starts_with($operationId, 'admin.'));
        }
        foreach ($this->operationsById($this->openApiDocument()) as $operationId => $operation) {
            $this->assertFalse(str_starts_with($operationId, 'member.'));
        }
    }

    public function test_generated_openapi_document_uses_the_application_api_prefix_and_only_api_middleware_routes(): void
    {
        foreach (['client', 'admin'] as $api) {
            $document = $this->openApiDocument($api);
            $this->assertSame([['url' => 'http://localhost']], $document['servers']);
            $prefix = $api === 'admin' ? ApiRouting::adminPath('/') : ApiRouting::path('/');

            foreach (array_keys($document['paths']) as $path) {
                $this->assertStringStartsWith('/', $path);
                if ($path !== ApiRouting::path('/system-settings/public')) {
                    $this->assertStringStartsWith($prefix.'/', $path);
                }
            }

            foreach (['/', '/up', '/docs/api', '/docs/api.json', '/docs/client-api', '/docs/client-api.json', '/docs/admin-api', '/docs/admin-api.json'] as $nonApiPath) {
                $this->assertArrayNotHasKey($nonApiPath, $document['paths']);
            }
        }
    }

    public function test_generated_openapi_document_uses_business_response_envelope_and_filters(): void
    {
        $document = $this->openApiDocument();
        $loginResponseSchema = $document['paths'][ApiRouting::adminPath('/auth/login')]['post']['responses']['200']['content']['application/json']['schema'];

        $this->assertSame(['success', 'code', 'message', 'data', 'request_id'], $loginResponseSchema['required']);
        $this->assertArrayHasKey('success', $loginResponseSchema['properties']);
        $this->assertArrayHasKey('code', $loginResponseSchema['properties']);
        $this->assertArrayHasKey('message', $loginResponseSchema['properties']);
        $this->assertArrayHasKey('data', $loginResponseSchema['properties']);
        $this->assertArrayHasKey('request_id', $loginResponseSchema['properties']);

        $systemConfigParameters = collect($document['paths'][ApiRouting::adminPath('/system-configs')]['get']['parameters'])
            ->pluck('name')
            ->all();

        foreach (['key', 'name', 'config_group', 'type', 'is_public', 'is_active', 'keyword', 'sorts', 'page_size', 'page'] as $parameter) {
            $this->assertContains($parameter, $systemConfigParameters);
        }

        $activityLogParameters = collect($document['paths'][ApiRouting::adminPath('/activity-logs')]['get']['parameters'])
            ->pluck('name')
            ->all();
        $loginLogParameters = collect($document['paths'][ApiRouting::adminPath('/login-logs')]['get']['parameters'])
            ->pluck('name')
            ->all();

        foreach (['log_name', 'event', 'subject_type', 'subject_id', 'causer_id', 'created_at[]', 'sorts', 'page_size', 'page'] as $parameter) {
            $this->assertContains($parameter, $activityLogParameters);
        }

        foreach (['guard', 'event', 'successful', 'account', 'subject_id', 'ip_address', 'created_at[]', 'sorts', 'page_size', 'page'] as $parameter) {
            $this->assertContains($parameter, $loginLogParameters);
        }

        foreach ([$systemConfigParameters, $activityLogParameters, $loginLogParameters] as $parameters) {
            $this->assertNotContains('sort', $parameters);
            $this->assertCount(count(array_unique($parameters)), $parameters);
        }

        $this->assertSame('bearer', $document['components']['securitySchemes']['http']['scheme'] ?? null);
    }

    public function test_generated_openapi_document_uses_runtime_query_parameter_names_and_user_pagination(): void
    {
        $document = $this->openApiDocument();
        $parameters = fn (string $path): array => collect($document['paths'][ApiRouting::adminPath($path)]['get']['parameters'] ?? [])
            ->keyBy('name')
            ->all();

        foreach ([
            '/activity-logs',
            '/login-logs',
            '/dictionary-types',
            '/dictionary-items',
            '/system-configs',
        ] as $path) {
            $pathParameters = $parameters($path);
            $names = array_keys($pathParameters);
            $this->assertContains('sorts', $names, "{$path} must document the runtime sorts parameter.");
            $this->assertNotContains('sort', $names, "{$path} must not document the unused sort parameter.");
            $this->assertArrayNotHasKey('enum', $pathParameters['sorts']['schema']);
            $this->assertNotNull($pathParameters['sorts']['schema']['pattern'] ?? null);
            $this->assertMatchesRegularExpression(
                '/'.$pathParameters['sorts']['schema']['pattern'].'/',
                '-created_at,id',
            );
        }

        $dictionaryItemParameters = $parameters('/dictionary-items');
        $this->assertArrayHasKey('type_code', $dictionaryItemParameters);
        $this->assertArrayNotHasKey('type_code:type$code', $dictionaryItemParameters);

        $userParameters = $parameters('/users');
        $this->assertSame('integer', $userParameters['page']['schema']['type'] ?? null);
        $this->assertSame(1, $userParameters['page']['schema']['minimum'] ?? null);
        $this->assertSame('integer', $userParameters['page_size']['schema']['type'] ?? null);
        $this->assertSame(15, $userParameters['page_size']['schema']['default'] ?? null);
        $this->assertSame(1, $userParameters['page_size']['schema']['minimum'] ?? null);
        $this->assertSame(100, $userParameters['page_size']['schema']['maximum'] ?? null);
    }

    public function test_generated_openapi_document_uses_runtime_role_id_type(): void
    {
        $role = $this->openApiDocument()['components']['schemas']['RoleResource'];

        $this->assertSame('integer', $role['properties']['id']['type'] ?? null);
        $this->assertSame('int64', $role['properties']['id']['format'] ?? null);
    }

    public function test_filter_query_schemas_preserve_form_request_scalar_constraints(): void
    {
        $document = $this->openApiDocument();

        foreach ([
            'activity-logs' => ListActivityLogsRequest::class,
            'login-logs' => ListLoginLogsRequest::class,
            'dictionary-types' => ListDictionaryTypesRequest::class,
            'dictionary-items' => ListDictionaryItemsRequest::class,
            'system-configs' => ListSystemConfigsRequest::class,
        ] as $path => $requestClass) {
            $parameters = collect($document['paths'][ApiRouting::adminPath('/'.$path)]['get']['parameters'])->keyBy('name');

            foreach ((new $requestClass)->rules() as $field => $rules) {
                if ($field === 'page_size' || str_contains($field, '*') || in_array('array', $rules, true) || in_array('ip', $rules, true)) {
                    continue;
                }

                $schema = $parameters[$field]['schema'];
                $type = array_values(array_intersect(['string', 'integer', 'boolean'], $rules))[0];
                $this->assertSame(in_array('nullable', $rules, true) ? [$type, 'null'] : $type, $schema['type'], $path.'.'.$field);
                $this->assertFalse($parameters[$field]['required'] ?? false);
                $this->assertArrayNotHasKey('readOnly', $schema);

                foreach ($rules as $rule) {
                    if (str_starts_with($rule, 'max:')) {
                        $this->assertSame((int) substr($rule, 4), $schema[$type === 'integer' ? 'maximum' : 'maxLength']);
                    }
                    if (str_starts_with($rule, 'min:')) {
                        $this->assertSame((int) substr($rule, 4), $schema['minimum']);
                    }
                }
            }
        }
    }

    public function test_generated_admin_resource_primary_keys_are_read_only_without_marking_other_fields(): void
    {
        $schemas = $this->openApiDocument()['components']['schemas'];

        foreach (['ActivityLogResource', 'LoginLogResource', 'MenuResource', 'MemberResource', 'RoleResource'] as $schemaName) {
            $schema = $schemas[$schemaName];
            $this->assertSame(
                ['type' => 'integer', 'format' => 'int64', 'readOnly' => true],
                $schema['properties']['id'],
                $schemaName,
            );
            $this->assertContains('id', $schema['required']);

            foreach ($schema['properties'] as $field => $property) {
                if ($field !== 'id') {
                    $this->assertArrayNotHasKey('readOnly', $property, "{$schemaName}.{$field}");
                }
            }
        }
    }

    public function test_remaining_admin_resource_primary_keys_are_read_only_without_adding_a_format(): void
    {
        $schemas = $this->openApiDocument()['components']['schemas'];

        foreach (['UserResource', 'PermissionResource', 'DictionaryTypeResource', 'DictionaryItemResource', 'SystemConfigResource', 'FileDirectoryResource'] as $schemaName) {
            $schema = $schemas[$schemaName];
            $this->assertSame(['type' => 'integer', 'readOnly' => true], $schema['properties']['id'], $schemaName);
            $this->assertContains('id', $schema['required']);

            foreach ($schema['properties'] as $field => $property) {
                if ($field !== 'id' && ! ($schemaName === 'DictionaryTypeResource' && $field === 'items_count')) {
                    $this->assertArrayNotHasKey('readOnly', $property, "{$schemaName}.{$field}");
                }
            }
        }

        $this->assertSame('#/components/schemas/DictionaryItemResource', $schemas['DictionaryTypeResource']['properties']['items']['items']['$ref']);
        $this->assertSame('#/components/schemas/DictionaryTypeResource', $schemas['DictionaryItemResource']['properties']['type']['$ref']);
        $this->assertSame(['id', 'name', 'display_name', 'is_active'], $schemas['MenuResource']['properties']['permissions']['items']['required']);
    }

    public function test_client_member_primary_key_is_read_only_without_changing_other_fields_or_response_references(): void
    {
        $document = $this->openApiDocument('client');
        $member = $document['components']['schemas']['MemberResource'];

        $this->assertSame([
            'id' => ['type' => 'integer', 'readOnly' => true],
            'name' => ['type' => ['string', 'null']],
            'email' => ['type' => ['string', 'null']],
            'mobile' => ['type' => ['string', 'null']],
            'is_active' => ['type' => 'boolean'],
            'last_login_at' => ['type' => ['string', 'null']],
        ], $member['properties']);
        $this->assertSame(['id', 'name', 'email', 'mobile', 'is_active', 'last_login_at'], $member['required']);

        foreach (['login' => 'post', 'refresh' => 'post', 'me' => 'get'] as $action => $method) {
            $response = $document['paths'][ApiRouting::path('/auth/'.$action)][$method]['responses']['200']['content']['application/json']['schema'];
            $this->assertSame('#/components/schemas/MemberResource', $response['properties']['data']['properties']['member']['$ref']);
        }

        $adminMember = $this->openApiDocument()['components']['schemas']['MemberResource'];
        $this->assertSame(['type' => 'integer', 'format' => 'int64', 'readOnly' => true], $adminMember['properties']['id']);
    }

    public function test_admin_read_only_primary_keys_do_not_affect_request_inputs(): void
    {
        $document = $this->openApiDocument();
        $schemas = $document['components']['schemas'];

        foreach (['StoreDictionaryItemRequest', 'UpdateDictionaryItemRequest'] as $schemaName) {
            $this->assertSame(['type' => 'integer'], $schemas[$schemaName]['properties']['dictionary_type_id'], $schemaName);
        }
        $this->assertSame(['type' => ['integer', 'null']], $schemas['StoreFileDirectoryRequest']['properties']['parent_id']);

        foreach (['StoreMenuRequest', 'UpdateMenuRequest'] as $schemaName) {
            $this->assertSame(['type' => ['integer', 'null']], $schemas[$schemaName]['properties']['parent_id']);
            $this->assertSame(['type' => 'integer', 'format' => 'int64', 'minimum' => 1], $schemas[$schemaName]['properties']['permission_ids']['items']);
        }

        foreach ($this->operationsById($document) as $operationId => $operation) {
            foreach ($operation['parameters'] ?? [] as $parameter) {
                $this->assertArrayNotHasKey('readOnly', $parameter['schema'] ?? [], $operationId);
            }
        }
    }

    public function test_generated_openapi_document_preserves_resource_scalar_types(): void
    {
        $document = $this->openApiDocument();
        $schemas = $document['components']['schemas'];

        foreach ([
            'UserResource' => ['id' => 'integer', 'is_active' => 'boolean'],
            'DictionaryItemResource' => ['id' => 'integer', 'dictionary_type_id' => 'integer', 'sort' => 'integer', 'is_active' => 'boolean'],
            'DictionaryTypeResource' => ['id' => 'integer', 'sort' => 'integer', 'is_active' => 'boolean'],
            'PermissionResource' => ['id' => 'integer', 'sort' => 'integer', 'is_system' => 'boolean', 'is_active' => 'boolean'],
            'SystemConfigResource' => ['id' => 'integer', 'sort' => 'integer', 'is_public' => 'boolean', 'is_active' => 'boolean'],
            'LoginLogResource' => ['successful' => 'boolean'],
            'MenuResource' => ['sort' => 'integer', 'is_visible' => 'boolean', 'is_active' => 'boolean'],
        ] as $resource => $properties) {
            foreach ($properties as $property => $type) {
                $this->assertSame($type, $schemas[$resource]['properties'][$property]['type'], "{$resource}.{$property} must match its runtime scalar type.");
            }
        }
    }

    public function test_generated_openapi_document_preserves_nullable_resource_strings(): void
    {
        $document = $this->openApiDocument();
        $schemas = $document['components']['schemas'];

        foreach ([
            'UserResource' => ['last_login_ip'],
            'DictionaryItemResource' => ['value', 'description'],
            'DictionaryTypeResource' => ['description'],
            'PermissionResource' => ['display_name', 'group', 'description'],
            'SystemConfigResource' => ['description'],
            'LoginLogResource' => ['account', 'subject_type', 'failure_reason', 'ip_address', 'user_agent', 'request_id'],
            'MenuResource' => ['path', 'component', 'icon'],
        ] as $resource => $properties) {
            foreach ($properties as $property) {
                $this->assertEqualsCanonicalizing(
                    ['string', 'null'],
                    (array) $schemas[$resource]['properties'][$property]['type'],
                    "{$resource}.{$property} must allow its runtime null value.",
                );
            }
        }
    }

    public function test_generated_openapi_document_declares_safety_validation_for_resource_deletion(): void
    {
        $document = $this->openApiDocument();

        $this->assertSame('#/components/responses/ApiValidationErrorResponse', $document['paths'][ApiRouting::adminPath('/users/{user}')]['delete']['responses']['422']['$ref']);
        foreach (['/menus/{menu}', '/permissions/{permission}', '/roles/{role}', '/dictionary-types/{dictionaryType}'] as $path) {
            $responses = $document['paths'][ApiRouting::adminPath($path)]['delete']['responses'];
            $this->assertSame('#/components/responses/ApiConflictResponse', $responses['409']['$ref']);
            $this->assertArrayNotHasKey('422', $responses);
        }
    }

    public function test_partial_updates_are_patch_only_and_all_documented_operations_have_unique_ids(): void
    {
        $document = $this->openApiDocument();
        $updatePaths = [
            '/files/{file}',
            '/members/{member}',
            '/menus/{menu}',
            '/roles/{role}',
            '/permissions/{permission}',
            '/users/{user}',
            '/dictionary-types/{dictionaryType}',
            '/dictionary-items/{dictionaryItem}',
            '/system-configs/{systemConfig}',
        ];

        foreach ($updatePaths as $path) {
            $pathItem = $document['paths'][ApiRouting::adminPath($path)];
            $this->assertArrayNotHasKey('put', $pathItem);
            $this->assertArrayHasKey('operationId', $pathItem['patch']);
        }

        $ids = [];
        foreach (['admin', 'client'] as $audience) {
            foreach ($this->openApiDocument($audience)['paths'] as $methods) {
                foreach ($methods as $operation) {
                    $this->assertNotEmpty($operation['operationId']);
                    $ids[$audience][] = $operation['operationId'];
                }
            }
            $this->assertSame($ids[$audience], array_values(array_unique($ids[$audience])));
        }

        $this->assertSame(['system-settings.public'], array_values(array_intersect($ids['admin'], $ids['client'])));
    }

    public function test_generated_openapi_document_uses_precise_auth_token_schema(): void
    {
        foreach ([
            ['client', ApiRouting::path('/auth/login')],
            ['client', ApiRouting::path('/auth/refresh')],
            ['admin', ApiRouting::adminPath('/auth/login')],
            ['admin', ApiRouting::adminPath('/auth/refresh')],
        ] as [$api, $path]) {
            $document = $this->openApiDocument($api);
            $dataProperties = $document['paths'][$path]['post']['responses']['200']['content']['application/json']['schema']['properties']['data']['properties'];

            $this->assertSame(['type' => 'string'], $dataProperties['access_token'], "{$path} access_token must be documented as string.");
            $this->assertSame(['type' => 'integer'], $dataProperties['expires_in'], "{$path} expires_in must be documented as integer seconds.");
            $this->assertFalse($this->schemaContainsType($dataProperties['access_token'], 'boolean'), "{$path} access_token must not include boolean.");
        }
    }

    public function test_generated_openapi_document_requires_bearer_security_for_refresh_authentication_failures(): void
    {
        foreach (['client' => ApiRouting::path('/auth/refresh'), 'admin' => ApiRouting::adminPath('/auth/refresh')] as $api => $path) {
            $document = $this->openApiDocument($api);
            $operation = $document['paths'][$path]['post'];

            $this->assertSame([['http' => []]], $operation['security']);
            $this->assertSame(
                '#/components/responses/ApiUnauthorizedResponse',
                $operation['responses']['401']['$ref'] ?? null,
                "{$path} must document invalid refresh tokens as authentication failures.",
            );
        }
    }

    public function test_permission_middleware_and_disabled_account_refresh_failures_document_forbidden_response(): void
    {
        $document = $this->openApiDocument();
        $operations = [...$this->operationsById($this->openApiDocument('client')), ...$this->operationsById($document)];
        $forbiddenOperationIds = collect(RouteFacade::getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => collect($route->gatherMiddleware())
                ->contains(fn (string $middleware): bool => str_starts_with($middleware, 'permission:')
                    || str_starts_with($middleware, 'account.active:')))
            ->map(fn (Route $route): ?string => $route->getName())
            ->filter()
            ->merge(['member.auth.refresh', 'admin.auth.refresh'])
            ->unique()
            ->values();

        foreach ($forbiddenOperationIds as $operationId) {
            $this->assertSame(
                '#/components/responses/ApiForbiddenResponse',
                $operations[$operationId]['responses']['403']['$ref'] ?? null,
                "{$operationId} must document HTTP 403.",
            );
        }

        foreach (['client', 'admin'] as $api) {
            $document = $this->openApiDocument($api);
            $forbiddenResponse = $document['components']['responses']['ApiForbiddenResponse'];
            $forbiddenSchema = $forbiddenResponse['content']['application/json']['schema'];
            $this->assertSame(['success', 'code', 'message', 'data', 'errors', 'request_id'], $forbiddenSchema['required']);
            $this->assertSame([false], $forbiddenSchema['properties']['success']['enum']);
            $this->assertSame(403, $forbiddenSchema['properties']['code']['const']);
            $this->assertSame(['account_inactive'], $forbiddenSchema['properties']['error_code']['enum']);
            $this->assertSame('string', $forbiddenResponse['headers']['X-Request-Id']['schema']['type']);

            foreach (['data', 'errors'] as $property) {
                $this->assertStrictEmptyObjectSchema($forbiddenSchema['properties'][$property]);
            }
        }
    }

    public function test_throttled_operations_document_rate_limit_error_contract(): void
    {
        $document = $this->openApiDocument();

        foreach ([
            ['client', ApiRouting::path('/auth/login'), 'post'],
            ['client', ApiRouting::path('/auth/refresh'), 'post'],
            ['client', ApiRouting::path('/auth/me'), 'get'],
            ['client', ApiRouting::path('/auth/password'), 'put'],
            ['client', ApiRouting::path('/auth/logout'), 'post'],
            ['admin', ApiRouting::adminPath('/auth/login'), 'post'],
        ] as [$api, $path, $method]) {
            $operationDocument = $this->openApiDocument($api);
            $this->assertSame(
                '#/components/responses/ApiRateLimitResponse',
                $operationDocument['paths'][$path][$method]['responses']['429']['$ref'] ?? null,
                "{$method} {$path} must document HTTP 429.",
            );
        }

        $response = $document['components']['responses']['ApiRateLimitResponse'];
        $schema = $response['content']['application/json']['schema'];
        $this->assertSame(['success', 'code', 'message', 'data', 'errors', 'request_id'], $schema['required']);
        $this->assertSame([false], $schema['properties']['success']['enum']);
        $this->assertSame(429, $schema['properties']['code']['const']);
        $this->assertStrictEmptyObjectSchema($schema['properties']['data']);
        $this->assertStrictEmptyObjectSchema($schema['properties']['errors']);

        foreach (['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'] as $header) {
            $this->assertSame('integer', $response['headers'][$header]['schema']['type'] ?? null);
        }
    }

    public function test_generated_openapi_document_centralizes_error_envelopes_and_headers(): void
    {
        foreach (['client', 'admin'] as $api) {
            $document = $this->openApiDocument($api);
            $expectedComponents = [
                401 => 'ApiUnauthorizedResponse',
                403 => 'ApiForbiddenResponse',
                404 => 'ApiNotFoundResponse',
                409 => 'ApiConflictResponse',
                413 => 'ApiContentTooLargeResponse',
                422 => 'ApiValidationErrorResponse',
                429 => 'ApiRateLimitResponse',
                500 => 'ApiServerErrorResponse',
                503 => 'ApiServiceUnavailableResponse',
            ];
            if ($api === 'client') {
                unset($expectedComponents[404], $expectedComponents[409]);
            }
            $expectedComponentNames = array_values($expectedComponents);
            if ($api === 'admin') {
                $expectedComponentNames = [...$expectedComponentNames,
                    'ApiFileDeleteFailedResponse',
                    'ApiFileDirectoryConflictResponse',
                    'ApiManagedSystemSettingConflictResponse',
                ];
            }

            foreach ($expectedComponentNames as $componentName) {
                $this->assertArrayHasKey($componentName, $document['components']['responses']);
            }

            foreach ($expectedComponents as $status => $component) {
                $response = $document['components']['responses'][$component];
                $schema = $response['content']['application/json']['schema'];
                $required = ['success', 'code', 'message', 'data', 'errors', 'request_id'];

                $this->assertSame($required, $schema['required']);
                $this->assertSame([false], $schema['properties']['success']['enum']);
                $this->assertSame($status, $schema['properties']['code']['const']);
                $this->assertStrictEmptyObjectSchema($schema['properties']['data']);
                $this->assertSame('string', $response['headers']['X-Request-Id']['schema']['type']);

                if ($status === 422) {
                    $this->assertSame('object', $schema['properties']['errors']['type']);
                    $this->assertStringContainsString('first failing field', $schema['properties']['errors']['description']);
                    $this->assertSame('array', $schema['properties']['errors']['additionalProperties']['type']);
                    $this->assertSame('string', $schema['properties']['errors']['additionalProperties']['items']['type']);
                } else {
                    $this->assertStrictEmptyObjectSchema($schema['properties']['errors']);
                }
            }

            foreach ($document['paths'] as $path => $pathItem) {
                foreach ($pathItem as $method => $operation) {
                    foreach ($operation['responses'] as $status => $response) {
                        $resolved = isset($response['$ref'])
                            ? $document['components']['responses'][str($response['$ref'])->afterLast('/')->toString()]
                            : $response;

                        $this->assertArrayHasKey(
                            'X-Request-Id',
                            $resolved['headers'] ?? [],
                            "{$method} {$path} response {$status} must document X-Request-Id.",
                        );
                    }

                    $this->assertSame(
                        '#/components/responses/ApiServerErrorResponse',
                        $operation['responses']['500']['$ref'] ?? null,
                        "{$method} {$path} must document HTTP 500.",
                    );
                }
            }
        }
    }

    public function test_member_auth_operations_document_actual_error_boundaries(): void
    {
        $document = $this->openApiDocument('client');
        $operations = [
            [ApiRouting::path('/auth/login'), 'post'],
            [ApiRouting::path('/auth/refresh'), 'post'],
            [ApiRouting::path('/auth/me'), 'get'],
            [ApiRouting::path('/auth/password'), 'put'],
            [ApiRouting::path('/auth/logout'), 'post'],
        ];

        foreach ($operations as [$path, $method]) {
            $responses = $document['paths'][$path][$method]['responses'];
            $this->assertSame('#/components/responses/ApiUnauthorizedResponse', $responses['401']['$ref'] ?? null);
            $this->assertSame('#/components/responses/ApiRateLimitResponse', $responses['429']['$ref'] ?? null);
            $this->assertSame('#/components/responses/ApiServerErrorResponse', $responses['500']['$ref'] ?? null);
        }

        foreach ([
            [ApiRouting::path('/auth/refresh'), 'post'],
            [ApiRouting::path('/auth/me'), 'get'],
            [ApiRouting::path('/auth/password'), 'put'],
            [ApiRouting::path('/auth/logout'), 'post'],
        ] as [$path, $method]) {
            $this->assertSame(
                '#/components/responses/ApiForbiddenResponse',
                $document['paths'][$path][$method]['responses']['403']['$ref'] ?? null,
            );
        }

        foreach ([[ApiRouting::path('/auth/login'), 'post'], [ApiRouting::path('/auth/password'), 'put']] as [$path, $method]) {
            $this->assertSame(
                '#/components/responses/ApiValidationErrorResponse',
                $document['paths'][$path][$method]['responses']['422']['$ref'] ?? null,
            );
        }

        foreach ([
            [ApiRouting::path('/auth/login'), 'post'],
            [ApiRouting::path('/auth/refresh'), 'post'],
            [ApiRouting::path('/auth/password'), 'put'],
            [ApiRouting::path('/auth/logout'), 'post'],
        ] as [$path, $method]) {
            $this->assertSame(
                '#/components/responses/ApiContentTooLargeResponse',
                $document['paths'][$path][$method]['responses']['413']['$ref'] ?? null,
            );
        }
    }

    public function test_generated_openapi_document_uses_precise_admin_permission_names_schema(): void
    {
        $document = $this->openApiDocument();

        foreach ([
            [ApiRouting::adminPath('/auth/login'), 'post'],
            [ApiRouting::adminPath('/auth/me'), 'get'],
            [ApiRouting::adminPath('/auth/refresh'), 'post'],
        ] as [$path, $method]) {
            $permissionNames = $document['paths'][$path][$method]['responses']['200']['content']['application/json']['schema']['properties']['data']['properties']['permission_names'];

            $this->assertSame('array', $permissionNames['type'] ?? null, "{$path} permission_names must be documented as an array.");
            $this->assertSame(['type' => 'string'], $permissionNames['items'] ?? null, "{$path} permission_names items must be documented as strings.");
            $this->assertArrayNotHasKey('anyOf', $permissionNames, "{$path} permission_names must not fall back to an ambiguous union.");
        }
    }

    public function test_each_catalog_documents_its_own_resource_type(): void
    {
        $paths = $this->openApiDocument()['paths'];

        foreach ([
            'users' => 'UserResource',
            'members' => 'MemberResource',
            'dictionary-types' => 'DictionaryTypeResource',
            'dictionary-items' => 'DictionaryItemResource',
            'system-configs' => 'SystemConfigResource',
            'activity-logs' => 'ActivityLogResource',
            'login-logs' => 'LoginLogResource',
            'roles' => 'RoleResource',
            'permissions' => 'PermissionResource',
            'menus' => 'MenuResource',
            'menus/tree' => 'NavigationMenuResource',
            'files' => 'FileResource',
            'file-directories' => 'FileDirectoryResource',
        ] as $path => $resource) {
            $schema = $paths[ApiRouting::adminPath('/'.$path)]['get']['responses']['200']['content']['application/json']['schema'];
            $items = $schema['properties']['data']['items'];
            $this->assertSame('#/components/schemas/'.$resource, $items['$ref'] ?? $items['allOf'][0]['$ref'] ?? null, $path);
        }
    }

    public function test_generated_openapi_document_uses_pagination_metadata_for_paginated_admin_indexes(): void
    {
        $document = $this->openApiDocument();

        foreach ([
            ApiRouting::adminPath('/users'),
            ApiRouting::adminPath('/members'),
            ApiRouting::adminPath('/files'),
            ApiRouting::adminPath('/dictionary-types'),
            ApiRouting::adminPath('/dictionary-items'),
            ApiRouting::adminPath('/system-configs'),
            ApiRouting::adminPath('/activity-logs'),
            ApiRouting::adminPath('/login-logs'),
        ] as $path) {
            $schema = $document['paths'][$path]['get']['responses']['200']['content']['application/json']['schema'];

            $this->assertSame(['success', 'code', 'message', 'data', 'meta', 'request_id'], $schema['required'], "{$path} must document pagination meta.");
            $this->assertArrayHasKey('meta', $schema['properties'], "{$path} must include pagination meta property.");
            $this->assertSame(
                ['pagination', 'page', 'page_size', 'has_more', 'total'],
                $schema['properties']['meta']['required'],
                "{$path} must document the business pagination metadata shape.",
            );
        }
    }

    public function test_generated_openapi_document_separates_profile_updates_from_password_operations(): void
    {
        $document = $this->openApiDocument();
        $schemas = $document['components']['schemas'];

        $this->assertArrayNotHasKey('password', $schemas['UpdateUserRequest']['properties']);

        foreach ([
            ['admin', ApiRouting::adminPath('/auth/password'), ['current_password', 'password', 'password_confirmation']],
            ['client', ApiRouting::path('/auth/password'), ['current_password', 'password', 'password_confirmation']],
            ['admin', ApiRouting::adminPath('/users/{user}/password'), ['password', 'password_confirmation']],
        ] as [$api, $path, $required]) {
            $operationDocument = $this->openApiDocument($api);
            $reference = $operationDocument['paths'][$path]['put']['requestBody']['content']['application/json']['schema']['$ref'];
            $passwordSchema = $this->referencedSchema($operationDocument, $reference);

            $this->assertSame($required, $passwordSchema['required']);
            $this->assertSame(8, $passwordSchema['properties']['password']['minLength']);
            $this->assertSame(255, $passwordSchema['properties']['password']['maxLength']);
            $this->assertStringContainsString('72 bytes', $passwordSchema['properties']['password']['description'] ?? '');
            $this->assertStringContainsString('NUL', $passwordSchema['properties']['password']['description'] ?? '');
            $this->assertSame(8, $passwordSchema['properties']['password_confirmation']['minLength']);
            $this->assertSame(255, $passwordSchema['properties']['password_confirmation']['maxLength']);
        }

        $this->assertSame(8, $schemas['StoreUserRequest']['properties']['password']['minLength']);
        $this->assertSame(255, $schemas['StoreUserRequest']['properties']['password']['maxLength']);
    }

    public function test_state_conflicts_and_unconfirmed_revocation_have_explicit_http_contracts(): void
    {
        $document = $this->openApiDocument();
        $operations = $this->operationsById($document);
        foreach (['admin.files.update', 'admin.users.update', 'admin.users.destroy', 'admin.users.roles.update'] as $id) {
            $responses = $operations[$id]['responses'];
            $this->assertSame('#/components/responses/ApiConflictResponse', $responses[409]['$ref'] ?? null, $id);
            $this->assertSame('#/components/responses/ApiValidationErrorResponse', $responses[422]['$ref'] ?? null, $id);
        }

        foreach (['admin.auth.logout', 'admin.auth.refresh'] as $id) {
            $this->assertSame('#/components/responses/ApiServiceUnavailableResponse', $operations[$id]['responses'][503]['$ref'] ?? null);
        }
        $this->assertSame('integer', $document['components']['responses']['ApiServiceUnavailableResponse']['headers']['Retry-After']['schema']['type']);
    }

    public function test_nonempty_names_and_operation_specific_constraints_are_documented(): void
    {
        $document = $this->openApiDocument();
        $operations = $this->operationsById($document);
        foreach (['DictionaryItem', 'DictionaryType', 'FileDirectory', 'Menu', 'Permission', 'Role', 'SystemConfig', 'User'] as $name) {
            $schema = $document['components']['schemas']["Store{$name}Request"];
            $this->assertContains('name', $schema['required']);
            $this->assertSame(1, $schema['properties']['name']['minLength'] ?? null, $name);
        }
        $this->assertSame(1, $document['components']['schemas']['UpdateBasicSystemSettingsRequest']['properties']['system_name']['minLength']);
        foreach (['admin.login-logs.index', 'admin.activity-logs.index'] as $id) {
            $date = collect($operations[$id]['parameters'])->firstWhere('name', 'created_at[]');
            $this->assertStringContainsString('start date', $date['description']);
            $this->assertStringContainsString('UTC', $date['description']);
        }
        $ip = collect($operations['admin.login-logs.index']['parameters'])->firstWhere('name', 'ip_address');
        $this->assertStringContainsString('IPv4 or IPv6', $ip['description']);
        foreach (['admin.users.update' => ['password'], 'admin.members.update' => ['password', 'password_confirmation', 'is_active', 'auth_version'], 'admin.files.store' => ['type']] as $id => $forbidden) {
            foreach ($forbidden as $field) {
                $this->assertStringContainsString($field, $operations[$id]['description'] ?? '', $id);
            }
        }
    }

    public function test_refresh_lock_contention_has_a_generic_retryable_service_unavailable_contract(): void
    {
        foreach (['client' => ApiRouting::path('/auth/refresh'), 'admin' => ApiRouting::adminPath('/auth/refresh')] as $api => $path) {
            $document = $this->openApiDocument($api);
            $this->assertSame(
                '#/components/responses/ApiServiceUnavailableResponse',
                $document['paths'][$path]['post']['responses']['503']['$ref'] ?? null,
            );

            $response = $document['components']['responses']['ApiServiceUnavailableResponse'];
            $schema = $response['content']['application/json']['schema'];
            $this->assertArrayNotHasKey('error_code', $schema['properties']);
            $this->assertSame('integer', $response['headers']['Retry-After']['schema']['type']);
        }
    }

    public function test_generated_openapi_document_keeps_bounded_admin_catalogs_unpaginated(): void
    {
        $document = $this->openApiDocument();

        foreach ([
            ApiRouting::adminPath('/roles'),
            ApiRouting::adminPath('/permissions'),
            ApiRouting::adminPath('/menus'),
            ApiRouting::adminPath('/menus/tree'),
            ApiRouting::adminPath('/file-directories'),
        ] as $path) {
            $schema = $document['paths'][$path]['get']['responses']['200']['content']['application/json']['schema'];

            $this->assertSame(['success', 'code', 'message', 'data', 'request_id'], $schema['required'], "{$path} must remain a bounded catalog response.");
            $this->assertArrayNotHasKey('meta', $schema['properties'], "{$path} must not document pagination meta.");
        }
    }

    public function test_generated_openapi_log_contract_uses_precise_date_ranges_bigint_ids_and_nullability(): void
    {
        $document = $this->openApiDocument();

        foreach ([ApiRouting::adminPath('/activity-logs'), ApiRouting::adminPath('/login-logs')] as $path) {
            $parameters = collect($document['paths'][$path]['get']['parameters'])->keyBy('name');
            $createdAt = $parameters['created_at[]']['schema'];

            $this->assertSame(['array', 'null'], $createdAt['type']);
            $this->assertSame(2, $createdAt['minItems']);
            $this->assertSame(2, $createdAt['maxItems']);
            $this->assertSame(['type' => 'string', 'format' => 'date'], $createdAt['items']);
            $this->assertSame(['integer', 'null'], $parameters['subject_id']['schema']['type']);
            $this->assertSame('int64', $parameters['subject_id']['schema']['format']);
        }

        $activityParameters = collect($document['paths'][ApiRouting::adminPath('/activity-logs')]['get']['parameters'])->keyBy('name');
        $this->assertSame(['integer', 'null'], $activityParameters['causer_id']['schema']['type']);
        $this->assertSame('int64', $activityParameters['causer_id']['schema']['format']);

        $activity = $document['components']['schemas']['ActivityLogResource']['properties'];
        $login = $document['components']['schemas']['LoginLogResource']['properties'];

        foreach ([$activity['id'], $login['id']] as $idSchema) {
            $this->assertSame('integer', $idSchema['type']);
            $this->assertSame('int64', $idSchema['format']);
        }

        foreach (['subject_id', 'causer_id'] as $property) {
            $this->assertSame(['integer', 'null'], $activity[$property]['type']);
            $this->assertSame('int64', $activity[$property]['format']);
        }

        foreach (['log_name', 'event', 'subject_type', 'causer_type'] as $property) {
            $this->assertSame(['string', 'null'], $activity[$property]['type']);
        }

        $this->assertSame(['integer', 'null'], $login['subject_id']['type']);
        $this->assertSame('int64', $login['subject_id']['format']);

        foreach ([$activity['properties'], $login['context']] as $payload) {
            $this->assertSame([
                ['type' => 'object', 'additionalProperties' => []],
                ['type' => 'array'],
            ], $payload['anyOf']);
        }
    }

    public function test_generated_openapi_dictionary_and_system_config_value_contracts_are_precise(): void
    {
        $schemas = $this->openApiDocument()['components']['schemas'];

        $dictionaryType = $schemas['DictionaryTypeResource'];
        $this->assertSame(['type' => 'integer', 'readOnly' => true], $dictionaryType['properties']['items_count']);
        $this->assertNotContains('items_count', $dictionaryType['required']);
        foreach (['StoreDictionaryTypeRequest', 'UpdateDictionaryTypeRequest'] as $schemaName) {
            $this->assertArrayNotHasKey('items_count', $schemas[$schemaName]['properties']);
            $this->assertNotContains('items_count', $schemas[$schemaName]['required'] ?? []);
        }

        foreach (['DictionaryItemResource', 'StoreDictionaryItemRequest', 'UpdateDictionaryItemRequest'] as $schemaName) {
            $meta = $schemas[$schemaName]['properties']['meta'];

            $this->assertSame([
                ['type' => 'object', 'additionalProperties' => []],
                ['type' => 'array'],
                ['type' => 'null'],
            ], $meta['anyOf']);
            $this->assertSame($schemaName === 'DictionaryItemResource', in_array('meta', $schemas[$schemaName]['required'] ?? [], true));
        }

        foreach (['StoreSystemConfigRequest', 'UpdateSystemConfigRequest'] as $schemaName) {
            $value = $schemas[$schemaName]['properties']['value'];

            $this->assertSame(['string', 'null'], $value['type']);
            $this->assertSame(10000, $value['maxLength']);
        }

        $resolvedValueTypes = collect($schemas['SystemConfigResource']['properties']['value']['anyOf'])
            ->pluck('type')
            ->all();
        $this->assertEqualsCanonicalizing([
            'string',
            'integer',
            'number',
            'boolean',
            'object',
            'array',
            'null',
        ], $resolvedValueTypes);
    }

    public function test_generated_openapi_menu_contract_uses_permission_collections_only(): void
    {
        $schemas = $this->openApiDocument()['components']['schemas'];
        $menuSchema = $schemas['MenuResource'];

        $this->assertContains('permissions', $menuSchema['required']);
        foreach (['permission_ids', 'permission_names', 'children', 'seed_key'] as $field) {
            $this->assertArrayNotHasKey($field, $menuSchema['properties']);
        }
        $navigation = $schemas['NavigationMenuResource'];
        $fields = ['id', 'name', 'code', 'type', 'path', 'component', 'icon', 'children'];
        $this->assertEqualsCanonicalizing($fields, array_keys($navigation['properties']));
        $this->assertEqualsCanonicalizing($fields, $navigation['required']);
        $this->assertSame('#/components/schemas/NavigationMenuResource', $navigation['properties']['children']['items']['$ref']);
        $operations = $this->operationsById($this->openApiDocument());
        $tree = $operations['admin.menus.tree']['responses']['200']['content']['application/json']['schema'];
        $this->assertSame('#/components/schemas/NavigationMenuResource', $tree['properties']['data']['items']['$ref']);
        $this->assertArrayNotHasKey('admin.roles.permissions.update', $operations);

        foreach (['StoreMenuRequest', 'UpdateMenuRequest', 'StoreRoleRequest', 'UpdateRoleRequest', 'SyncUserRolesRequest'] as $schemaName) {
            $properties = $schemas[$schemaName]['properties'];
            $key = $schemaName === 'SyncUserRolesRequest' ? 'role_ids' : 'permission_ids';
            $this->assertFalse($schemas[$schemaName]['additionalProperties']);
            $this->assertTrue($properties[$key]['uniqueItems']);
            $this->assertSame('integer', $properties[$key]['items']['type']);
            foreach (['permission_id', 'permission_name', 'permissions', 'roles', 'seed_key'] as $removed) {
                $this->assertArrayNotHasKey($removed, $properties);
            }
        }
    }

    public function test_generated_openapi_management_create_and_delete_operations_keep_http_200(): void
    {
        $document = $this->openApiDocument();

        foreach ([
            [ApiRouting::adminPath('/users'), 'post'],
            [ApiRouting::adminPath('/members'), 'post'],
            [ApiRouting::adminPath('/users/{user}'), 'delete'],
            [ApiRouting::adminPath('/roles'), 'post'],
            [ApiRouting::adminPath('/roles/{role}'), 'delete'],
            [ApiRouting::adminPath('/permissions'), 'post'],
            [ApiRouting::adminPath('/permissions/{permission}'), 'delete'],
            [ApiRouting::adminPath('/menus'), 'post'],
            [ApiRouting::adminPath('/menus/{menu}'), 'delete'],
            [ApiRouting::adminPath('/dictionary-types'), 'post'],
            [ApiRouting::adminPath('/dictionary-types/{dictionaryType}'), 'delete'],
            [ApiRouting::adminPath('/dictionary-items'), 'post'],
            [ApiRouting::adminPath('/dictionary-items/{dictionaryItem}'), 'delete'],
            [ApiRouting::adminPath('/system-configs'), 'post'],
            [ApiRouting::adminPath('/system-configs/{systemConfig}'), 'delete'],
        ] as [$path, $method]) {
            $responses = $document['paths'][$path][$method]['responses'];

            $this->assertArrayHasKey('200', $responses, "{$method} {$path} must document HTTP 200.");
            $this->assertArrayNotHasKey('201', $responses, "{$method} {$path} must not document HTTP 201.");
            $this->assertArrayNotHasKey('204', $responses, "{$method} {$path} must not document HTTP 204.");
        }
    }

    public function test_generated_openapi_document_exposes_exact_member_management_contract(): void
    {
        $document = $this->openApiDocument();
        $operations = $this->operationsById($document);

        foreach ([
            'admin.members.index',
            'admin.members.store',
            'admin.members.show',
            'admin.members.update',
            'admin.members.update-status',
            'admin.members.reset-password',
            'admin.members.invalidate-sessions',
        ] as $operationId) {
            $this->assertArrayHasKey($operationId, $operations);
        }

        $memberReference = $document['paths'][ApiRouting::adminPath('/members')]['get']['responses']['200']['content']['application/json']['schema']['properties']['data']['items']['$ref'];
        $memberSchema = $document['components']['schemas'][str($memberReference)->afterLast('/')->toString()];
        $this->assertSame([
            'id',
            'name',
            'email',
            'mobile',
            'is_active',
            'last_login_at',
            'last_login_ip',
            'created_at',
            'updated_at',
        ], $memberSchema['required']);
        $this->assertSame(['string', 'null'], $memberSchema['properties']['name']['type']);
        $this->assertSame($memberSchema['required'], array_keys($memberSchema['properties']));
        foreach (['created_at', 'updated_at'] as $field) {
            $this->assertSame(['type' => ['string', 'null']], $memberSchema['properties'][$field]);
        }
        $this->assertArrayNotHasKey('password', $memberSchema['properties']);
        $this->assertArrayNotHasKey('auth_version', $memberSchema['properties']);

        $clientDocument = $this->openApiDocument('client');
        $publicMemberReference = $clientDocument['paths'][ApiRouting::path('/auth/me')]['get']['responses']['200']['content']['application/json']['schema']['properties']['data']['properties']['member']['$ref'];
        $publicMember = $this->referencedSchema($clientDocument, $publicMemberReference);
        $this->assertSame([
            'id',
            'name',
            'email',
            'mobile',
            'is_active',
            'last_login_at',
        ], $publicMember['required']);
        $this->assertSame($publicMember['required'], array_keys($publicMember['properties']));
        $this->assertSame('integer', $publicMember['properties']['id']['type']);
        $this->assertSame('boolean', $publicMember['properties']['is_active']['type']);
        foreach (['name', 'email', 'mobile'] as $property) {
            $this->assertEqualsCanonicalizing(['string', 'null'], $publicMember['properties'][$property]['type']);
        }

        $storeMember = $document['components']['schemas']['StoreMemberRequest'];
        $storeMemberProperties = $storeMember['allOf'][0];
        $identityOptions = $storeMember['allOf'][1]['anyOf'];
        $this->assertSame(['name', 'password', 'password_confirmation'], $storeMemberProperties['required']);
        $this->assertSame(1, $storeMemberProperties['properties']['name']['minLength']);
        $this->assertSame(255, $storeMemberProperties['properties']['name']['maxLength']);
        $this->assertSame(8, $storeMemberProperties['properties']['password']['minLength']);
        $this->assertSame(255, $storeMemberProperties['properties']['password']['maxLength']);
        $this->assertSame(['email'], $identityOptions[0]['required']);
        $this->assertSame('string', $identityOptions[0]['properties']['email']['type']);
        $this->assertSame('email', $identityOptions[0]['properties']['email']['format']);
        $this->assertSame(1, $identityOptions[0]['properties']['email']['minLength']);
        $this->assertSame('.*\\S.*', $identityOptions[0]['properties']['email']['pattern']);
        $this->assertSame(['mobile'], $identityOptions[1]['required']);
        $this->assertSame('string', $identityOptions[1]['properties']['mobile']['type']);
        $this->assertSame(1, $identityOptions[1]['properties']['mobile']['minLength']);
        $this->assertSame('.*\\S.*', $identityOptions[1]['properties']['mobile']['pattern']);

        $updateMember = $document['components']['schemas']['UpdateMemberRequest'];
        $this->assertSame(['name', 'email', 'mobile'], array_keys($updateMember['properties']));
        $this->assertArrayNotHasKey('required', $updateMember);
        $this->assertSame(1, $updateMember['properties']['name']['minLength']);
        $this->assertSame(255, $updateMember['properties']['name']['maxLength']);
        $this->assertSame(['string', 'null'], $updateMember['properties']['email']['type']);
        $this->assertSame('email', $updateMember['properties']['email']['format']);
        $this->assertSame(255, $updateMember['properties']['email']['maxLength']);
        $this->assertSame(['string', 'null'], $updateMember['properties']['mobile']['type']);
        $this->assertSame(32, $updateMember['properties']['mobile']['maxLength']);
        $this->assertSame('Must not be an email address.', $updateMember['properties']['mobile']['description']);
        $this->assertSame('Must not be an email address.', $storeMemberProperties['properties']['mobile']['description']);

        $updateStatus = $document['components']['schemas']['UpdateMemberStatusRequest'];
        $this->assertSame(['is_active'], array_keys($updateStatus['properties']));
        $this->assertSame(['is_active'], $updateStatus['required']);
        $this->assertSame('boolean', $updateStatus['properties']['is_active']['type']);

        $resetPassword = $document['components']['schemas']['ResetMemberPasswordRequest'];
        $this->assertSame(['password', 'password_confirmation'], array_keys($resetPassword['properties']));
        $this->assertSame(['password', 'password_confirmation'], $resetPassword['required']);
        foreach ($resetPassword['properties'] as $passwordField) {
            $this->assertSame(8, $passwordField['minLength']);
            $this->assertSame(255, $passwordField['maxLength']);
        }

        $this->assertArrayNotHasKey(
            'requestBody',
            $document['paths'][ApiRouting::adminPath('/members/{member}/invalidate-sessions')]['post'],
        );

        $indexParameters = collect($document['paths'][ApiRouting::adminPath('/members')]['get']['parameters'])->pluck('name')->all();
        foreach (['page', 'page_size', 'keyword', 'is_active'] as $parameter) {
            $this->assertContains($parameter, $indexParameters);
        }
        $this->assertEqualsCanonicalizing(['page', 'page_size', 'keyword', 'is_active'], $indexParameters);
        $memberParameters = collect($document['paths'][ApiRouting::adminPath('/members')]['get']['parameters'])->keyBy('name');
        $this->assertSame('boolean', $memberParameters['is_active']['schema']['type']);
        $this->assertEqualsCanonicalizing(
            ['page', 'page_size', 'keyword', 'types[]', 'ungrouped', 'directory_id'],
            collect($document['paths'][ApiRouting::adminPath('/files')]['get']['parameters'])->pluck('name')->all(),
        );

        foreach (['members', 'files'] as $resource) {
            $search = collect($document['paths'][ApiRouting::adminPath('/'.$resource)]['get']['parameters'])
                ->firstWhere('name', 'keyword');
            $this->assertSame(
                'Substring search. Percent signs (%), underscores (_), and backslashes are matched literally.',
                $search['description'],
            );
            $this->assertSame(['string', 'null'], $search['schema']['type']);
            $this->assertSame(255, $search['schema']['maxLength']);
        }
        $fileParameters = collect($document['paths'][ApiRouting::adminPath('/files')]['get']['parameters'])->keyBy('name');
        $this->assertSame('integer', $fileParameters['directory_id']['schema']['type']);
    }

    public function test_generated_openapi_document_exposes_exact_system_settings_contract(): void
    {
        $document = $this->openApiDocument();
        $operations = $this->operationsById($document);
        $operationIds = [
            'system-settings.public',
            'admin.system-settings.show',
            'admin.system-settings.basic.update',
            'admin.system-settings.branding.update',
        ];

        foreach ($operationIds as $operationId) {
            $this->assertArrayHasKey($operationId, $operations);
        }

        $this->assertSame([['http' => []]], $document['security']);
        $this->assertSame([], $operations['system-settings.public']['security']);
        $this->assertSame(
            '#/components/responses/ApiRateLimitResponse',
            $operations['system-settings.public']['responses']['429']['$ref'],
        );
        foreach (array_slice($operationIds, 1) as $operationId) {
            $this->assertArrayNotHasKey('security', $operations[$operationId]);
            $this->assertSame('#/components/responses/ApiUnauthorizedResponse', $operations[$operationId]['responses']['401']['$ref']);
            $this->assertSame('#/components/responses/ApiForbiddenResponse', $operations[$operationId]['responses']['403']['$ref']);
        }
        foreach ($operationIds as $operationId) {
            $this->assertSame(
                '#/components/schemas/SystemSettingsResource',
                $operations[$operationId]['responses']['200']['content']['application/json']['schema']['properties']['data']['$ref'],
            );
        }
        $this->assertSame(
            '#/components/schemas/UpdateBasicSystemSettingsRequest',
            $operations['admin.system-settings.basic.update']['requestBody']['content']['application/json']['schema']['$ref'],
        );
        $this->assertSame(
            '#/components/schemas/UpdateBrandingSystemSettingsRequest',
            $operations['admin.system-settings.branding.update']['requestBody']['content']['application/json']['schema']['$ref'],
        );

        $settings = $document['components']['schemas']['SystemSettingsResource'];
        $clientDocument = $this->openApiDocument('client');
        $publicOperation = $clientDocument['paths'][ApiRouting::path('/system-settings/public')]['get'];
        $this->assertSame('system-settings.public', $publicOperation['operationId']);
        $this->assertSame([], $publicOperation['security']);
        $this->assertSame(
            $settings,
            $this->referencedSchema($clientDocument, $publicOperation['responses']['200']['content']['application/json']['schema']['properties']['data']['$ref']),
        );
        $this->assertSame(['basic', 'branding'], $settings['required']);
        $this->assertSame(
            ['system_name', 'copyright', 'icp_filing_number'],
            $settings['properties']['basic']['required'],
        );
        $this->assertSame(
            ['navigation_logo_url', 'login_logo_url', 'login_background_url', 'favicon_url'],
            $settings['properties']['branding']['required'],
        );
        $this->assertSame(
            $settings['properties']['basic']['required'],
            array_keys($settings['properties']['basic']['properties']),
        );
        $this->assertSame(
            $settings['properties']['branding']['required'],
            array_keys($settings['properties']['branding']['properties']),
        );
        foreach ($settings['properties']['basic']['required'] as $field) {
            $this->assertSame(['string', 'null'], $settings['properties']['basic']['properties'][$field]['type']);
        }
        foreach ($settings['properties']['branding']['required'] as $field) {
            $this->assertSame(['string', 'null'], $settings['properties']['branding']['properties'][$field]['type']);
            $this->assertSame('uri', $settings['properties']['branding']['properties'][$field]['format']);
            $this->assertSame('^[Hh][Tt][Tt][Pp][Ss]?://(?![^/?#]*@)', $settings['properties']['branding']['properties'][$field]['pattern']);
            $this->assertSame(2048, $settings['properties']['branding']['properties'][$field]['maxLength']);
        }

        $basicRequest = $document['components']['schemas']['UpdateBasicSystemSettingsRequest'];
        $this->assertFalse($basicRequest['additionalProperties'] ?? null);
        $this->assertSame(['system_name', 'copyright', 'icp_filing_number'], $basicRequest['required']);
        $this->assertSame($basicRequest['required'], array_keys($basicRequest['properties']));
        $this->assertSame('string', $basicRequest['properties']['system_name']['type']);
        $this->assertSame(['string', 'null'], $basicRequest['properties']['copyright']['type']);
        $this->assertSame(['string', 'null'], $basicRequest['properties']['icp_filing_number']['type']);
        $this->assertSame(100, $basicRequest['properties']['system_name']['maxLength']);
        $this->assertSame(1000, $basicRequest['properties']['copyright']['maxLength']);
        $this->assertSame(100, $basicRequest['properties']['icp_filing_number']['maxLength']);

        $brandingRequest = $document['components']['schemas']['UpdateBrandingSystemSettingsRequest'];
        $this->assertFalse($brandingRequest['additionalProperties'] ?? null);
        $this->assertSame([
            'navigation_logo_url',
            'login_logo_url',
            'login_background_url',
            'favicon_url',
        ], $brandingRequest['required']);
        $this->assertSame($brandingRequest['required'], array_keys($brandingRequest['properties']));
        foreach ($brandingRequest['required'] as $field) {
            $this->assertSame(['string', 'null'], $brandingRequest['properties'][$field]['type']);
            $this->assertSame('uri', $brandingRequest['properties'][$field]['format']);
            $this->assertSame('^[Hh][Tt][Tt][Pp][Ss]?://(?![^/?#]*@)', $brandingRequest['properties'][$field]['pattern']);
            $this->assertSame(2048, $brandingRequest['properties'][$field]['maxLength']);
        }

        foreach ([$settings, $settings['properties']['basic'], $settings['properties']['branding']] as $responseSchema) {
            $this->assertArrayNotHasKey('additionalProperties', $responseSchema);
        }

        foreach ([
            ['path' => '/system-configs', 'method' => 'post'],
            ['path' => '/system-configs/{systemConfig}', 'method' => 'patch'],
            ['path' => '/system-configs/{systemConfig}', 'method' => 'delete'],
        ] as $operation) {
            $conflict = $document['paths'][ApiRouting::adminPath($operation['path'])][$operation['method']]['responses']['409'];
            $this->assertSame('#/components/responses/ApiManagedSystemSettingConflictResponse', $conflict['$ref']);
        }
        $managedConflict = $document['components']['responses']['ApiManagedSystemSettingConflictResponse']['content']['application/json']['schema'];
        $this->assertSame(409, $managedConflict['properties']['code']['const']);
        $this->assertContains('error_code', $managedConflict['required']);
        $this->assertSame(['managed_system_setting_immutable'], $managedConflict['properties']['error_code']['enum']);

        $fileDelete = $document['paths'][ApiRouting::adminPath('/files/{file}')]['delete']['responses']['503'];
        $this->assertSame('#/components/responses/ApiFileDeleteFailedResponse', $fileDelete['$ref']);
        $fileDeleteFailure = $document['components']['responses']['ApiFileDeleteFailedResponse']['content']['application/json']['schema'];
        $this->assertSame(['file_delete_failed'], $fileDeleteFailure['properties']['error_code']['enum']);
    }

    public function test_generated_openapi_document_exposes_exact_file_management_contract(): void
    {
        $parameters = collect($this->openApiDocument()['paths'][ApiRouting::adminPath('/files')]['get']['parameters'])->keyBy('name');
        foreach (['ungrouped' => 'directory_id', 'directory_id' => 'ungrouped'] as $field => $conflict) {
            $this->assertStringContainsString('Cannot be combined with '.$conflict, $parameters[$field]['description']);
        }

        $document = $this->openApiDocument();
        $operations = $this->operationsById($document);

        foreach (['admin.files.index', 'admin.files.store', 'admin.files.update', 'admin.files.destroy', 'admin.file-directories.index', 'admin.file-directories.store', 'admin.file-directories.destroy'] as $operationId) {
            $this->assertArrayHasKey($operationId, $operations);
        }

        $this->assertArrayNotHasKey(ApiRouting::adminPath('/files/by-url'), $document['paths']);
        $this->assertArrayNotHasKey('type', $parameters);
        $typeFilter = collect($operations['admin.files.index']['parameters'])->firstWhere('name', 'types[]');
        $this->assertTrue($typeFilter['schema']['uniqueItems']);
        $this->assertSame(1, $typeFilter['schema']['minItems']);
        $this->assertFalse($typeFilter['required'] ?? false);
        $this->assertSame('array', $typeFilter['schema']['type']);
        $this->assertArrayNotHasKey('enum', $typeFilter['schema']);
        $this->assertSame(app(FileUploadPolicy::class)->types(), $typeFilter['schema']['items']['enum']);

        $path = ApiRouting::adminPath('/files');
        $requestBody = $document['paths'][$path]['post']['requestBody'];
        $this->assertSame(['multipart/form-data'], array_keys($requestBody['content']));
        $requestReference = $requestBody['content']['multipart/form-data']['schema']['$ref'];
        $requestSchema = $document['components']['schemas'][str($requestReference)->afterLast('/')->toString()];
        $this->assertSame(['file'], $requestSchema['required']);
        $this->assertArrayHasKey('directory_id', $requestSchema['properties']);
        $this->assertArrayNotHasKey('allowed_types', $requestSchema['properties']);
        $allowed = $requestSchema['properties']['allowed_types[]'];
        $this->assertSame('array', $allowed['type']);
        $this->assertSame(1, $allowed['minItems']);
        $this->assertSame(count(app(FileUploadPolicy::class)->types()), $allowed['maxItems']);
        $this->assertSame(app(FileUploadPolicy::class)->types(), $allowed['items']['enum']);
        $this->assertTrue($allowed['uniqueItems']);
        $this->assertSame('binary', $requestSchema['properties']['file']['format']);
        $this->assertArrayNotHasKey('type', $requestSchema['properties']);
        $this->assertSame(
            app(FileUploadPolicy::class)->openApiDescription(),
            $requestSchema['properties']['file']['description'],
        );
        $this->assertStringContainsString('image (JPG, JPEG, PNG, WEBP, GIF; max 5 MiB)', $requestSchema['properties']['file']['description']);
        $this->assertStringContainsString('document (PDF, TXT, CSV; max 20 MiB)', $requestSchema['properties']['file']['description']);
        $this->assertStringContainsString('video (MP4; max 100 MiB)', $requestSchema['properties']['file']['description']);
        $this->assertStringContainsString('100 MiB', $requestSchema['properties']['file']['description']);

        $fileReference = $document['paths'][$path]['get']['responses']['200']['content']['application/json']['schema']['properties']['data']['items']['$ref'];
        $fileSchema = $document['components']['schemas'][str($fileReference)->afterLast('/')->toString()];
        $this->assertSame([
            'id',
            'directory_id',
            'name',
            'type',
            'mime_type',
            'extension',
            'size',
            'url',
            'width',
            'height',
            'status',
            'created_at',
        ], $fileSchema['required']);
        $this->assertSame(['type' => ['string', 'null']], $fileSchema['properties']['created_at']);
        foreach (['id', 'size'] as $field) {
            $this->assertSame(['type' => 'integer', 'format' => 'int64', 'readOnly' => true], $fileSchema['properties'][$field]);
        }
        foreach (['width', 'height'] as $field) {
            $this->assertSame(['type' => ['integer', 'null'], 'readOnly' => true], $fileSchema['properties'][$field]);
        }
        foreach ($fileSchema['properties'] as $field => $property) {
            if (! in_array($field, ['id', 'size', 'width', 'height'], true)) {
                $this->assertArrayNotHasKey('readOnly', $property, $field);
            }
        }
        foreach (['StoreFileRequest', 'UpdateFileRequest'] as $schemaName) {
            $this->assertArrayNotHasKey('readOnly', $document['components']['schemas'][$schemaName]['properties']['directory_id']);
        }
        $this->assertArrayNotHasKey('UpdateFileByUrlRequest', $document['components']['schemas']);
        $this->assertArrayNotHasKey('DeleteFileByUrlRequest', $document['components']['schemas']);
        $this->assertSame(app(FileUploadPolicy::class)->types(), $fileSchema['properties']['type']['enum']);
        $this->assertSame(['image', 'document', 'video', 'audio', 'other'], $fileSchema['properties']['type']['enum']);
        $this->assertSame(['pending', 'ready', 'failed'], $fileSchema['properties']['status']['enum']);
        foreach (['disk', 'path', 'created_by'] as $internalProperty) {
            $this->assertArrayNotHasKey($internalProperty, $fileSchema['properties']);
        }

        $deleteResponse = $document['paths'][ApiRouting::adminPath('/files/{file}')]['delete']['responses']['503'];
        $this->assertSame('#/components/responses/ApiFileDeleteFailedResponse', $deleteResponse['$ref']);
        $fileDeleteFailed = $document['components']['responses']['ApiFileDeleteFailedResponse']['content']['application/json']['schema'];
        $this->assertSame(['file_delete_failed'], $fileDeleteFailed['properties']['error_code']['enum']);

    }

    public function test_generated_documents_resolve_all_local_references_independently(): void
    {
        foreach (['client', 'admin'] as $api) {
            $document = $this->openApiDocument($api);
            array_walk_recursive($document, function (mixed $value, string|int $key) use ($document, $api): void {
                if ($key !== '$ref' || ! is_string($value)) {
                    return;
                }
                $this->assertStringStartsWith('#/', $value, "{$api} must not depend on another API document.");
                $resolved = $document;
                foreach (explode('/', substr($value, 2)) as $segment) {
                    $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
                    $this->assertIsArray($resolved);
                    $this->assertArrayHasKey($segment, $resolved, "{$api}: {$value} must resolve in its own document.");
                    $resolved = $resolved[$segment];
                }
            });
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function openApiDocument(string $api = 'admin'): array
    {
        $path = base_path("docs/{$api}-api.json");

        $this->assertFileExists($path, 'Run composer docs:api before running the OpenAPI documentation tests.');

        $document = json_decode((string) file_get_contents($path), true);

        $this->assertIsArray($document);

        return $document;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    private function referencedSchema(array $document, string $reference): array
    {
        $this->assertStringStartsWith('#/components/schemas/', $reference);
        $name = str($reference)->afterLast('/')->toString();
        $this->assertArrayHasKey($name, $document['components']['schemas']);

        return $document['components']['schemas'][$name];
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function schemaContainsType(array $schema, string $type): bool
    {
        if (($schema['type'] ?? null) === $type) {
            return true;
        }

        foreach (['anyOf', 'oneOf', 'allOf'] as $combinedSchemaKey) {
            if (! isset($schema[$combinedSchemaKey]) || ! is_array($schema[$combinedSchemaKey])) {
                continue;
            }

            foreach ($schema[$combinedSchemaKey] as $combinedSchema) {
                if (is_array($combinedSchema) && $this->schemaContainsType($combinedSchema, $type)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function assertStrictEmptyObjectSchema(array $schema): void
    {
        $this->assertSame('object', $schema['type'] ?? null);
        $this->assertSame([], $schema['properties'] ?? null);
        $this->assertFalse($schema['additionalProperties'] ?? null);
        $this->assertSame(0, $schema['maxProperties'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, array<string, mixed>>
     */
    private function operationsById(array $document): array
    {
        return collect($document['paths'])
            ->flatMap(fn (array $path): array => collect($path)
                ->filter(fn (array $operation): bool => isset($operation['operationId']))
                ->keyBy('operationId')
                ->all())
            ->all();
    }
}
