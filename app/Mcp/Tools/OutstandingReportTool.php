<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ResolvesActingOrganization;
use App\Services\OutstandingAging;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Accounts-receivable aging for the current organization: how much is owed, by how overdue it is '
    .'(not yet due, 1-30, 31-60, 61-90, 90+ days). Reported per currency, since an organization may '
    .'invoice in several and those totals cannot be added together.'
)]
#[Name('outstanding-report')]
class OutstandingReportTool extends Tool
{
    use ResolvesActingOrganization;

    public function handle(Request $request): Response|ResponseFactory
    {
        $organization = $this->actingOrganization($request);

        if ($organization instanceof Response) {
            return $organization;
        }

        $validated = $request->validate([
            'customer' => 'string|max:255',
        ]);

        return Response::structured(
            (new OutstandingAging)->report($organization, $validated['customer'] ?? null)
        );
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'customer' => $schema->string()
                ->description('Limit the report to customers whose name matches this partial string.'),
        ];
    }
}
