<?php
namespace App\Services\Http;

/**
 * Base for the scoring-engine services in app/Services/Api.
 *
 * The scoring engine is reached only over GraphQL (BaseGraphQLService); the REST client,
 * the REST-only services and config/scoring.php (SCORING_* settings) were removed.
 */
class BaseHttpService
{
    /**
     * GraphQL client — every service method calls the scoring engine through this.
     */
    protected ?BaseGraphQLService $graphqlClient = null;

    public function __construct()
    {
        $this->graphqlClient = new BaseGraphQLService();
    }

    /**
     * Human-readable message from the last failed GraphQL call, or null on success.
     */
    public function getLastError(): ?string
    {
        return $this->graphqlClient ? $this->graphqlClient->getLastError() : null;
    }

    /**
     * Returns a placeholder response for GraphQL methods that are not yet implemented.
     * Callers see a clear signal instead of a silent null.
     */
    protected function graphqlNotImplemented(string $operation): object
    {
        return (object) [
            '_graphql_todo' => true,
            'operation'     => $operation,
            'message'       => "GraphQL implementation pending for [{$operation}].",
        ];
    }
}
