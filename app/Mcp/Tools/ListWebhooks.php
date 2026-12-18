<?php

namespace App\Mcp\Tools;

use App\Enums\TokenAbility;
use App\Mcp\Tools\Concerns\AuthorizesRequests;
use App\Models\Webhook;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Override;

#[Description('List webhook configurations with pagination. Requires the webhooks:view token ability.')]
class ListWebhooks extends Tool
{
    use AuthorizesRequests;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response|ResponseFactory
    {
        $this->authorize($request, TokenAbility::WebhooksView, TokenAbility::WebhooksCreate, TokenAbility::WebhooksUpdate, TokenAbility::WebhooksDelete, TokenAbility::WebhooksTest);

        $perPage = min(max((int) $request->get('per_page', 25), 1), 100);
        $page = max((int) $request->get('page', 1), 1);

        $results = Webhook::query()
            ->latest()
            ->paginate($perPage, ['*'], 'page', $page);

        $webhooks = array_map(
            static fn (Webhook $webhook): array => $webhook->toSafeArray(),
            $results->items(),
        );

        return Response::structured([
            'data'       => $webhooks,
            'pagination' => [
                'current_page' => $results->currentPage(),
                'per_page'     => $results->perPage(),
                'total'        => $results->total(),
                'last_page'    => $results->lastPage(),
            ],
        ]);
    }

    /**
     * Get the tool's input schema.
     */
    #[Override]
    public function schema(JsonSchema $schema): array
    {
        return [
            'per_page' => $schema->integer()->default(25)->min(1)->max(100),
            'page'     => $schema->integer()->default(1)->min(1),
        ];
    }
}
