<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Webkul\Attribute\Models\Attribute;
use Webkul\Attribute\Models\AttributeFamily;
use Webkul\Product\Enums\ProductType;
use Webkul\Product\Models\Product;
use Webkul\Product\Models\VariantStructure;
use Webkul\Product\Models\VariantStructureAxis;
use Webkul\Product\Repositories\ProductRepository;
use Webkul\User\Tests\Concerns\UserAssertions;
use Webkul\Webhook\Services\WebhookService;

uses(UserAssertions::class);

beforeEach(function (): void {
    $this->withoutMiddleware(PreventRequestForgery::class);

    Http::fake(['*' => Http::response(['ok' => true], 200)]);

    DB::table('webhooks')->delete();
    DB::table('webhooks')->insert([
        'name'       => 'Variant Create Test',
        'url'        => 'https://1.1.1.1/hook',
        'is_active'  => 1,
        'events'     => json_encode([WebhookService::EVENT_PRODUCT_CREATED]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->sizeCode = 'size_'.Str::random(8);

    $size = Attribute::factory()->create(['code' => $this->sizeCode, 'type' => 'select']);

    $this->sizeOption = $size->options->first()->code;

    $family = AttributeFamily::factory()->create(['code' => 'fam_'.Str::random(8)]);

    $structure = VariantStructure::create([
        'attribute_family_id' => $family->id,
        'code'                => 'bp_'.Str::random(8),
        'name'                => 'BP',
        'levels'              => 1,
    ]);

    VariantStructureAxis::insert([
        ['variant_structure_id' => $structure->id, 'attribute_id' => $size->id, 'level' => 'level_1', 'position' => 0],
    ]);

    $this->configurable = app(ProductRepository::class)->create([
        'type'                 => ProductType::Configurable->value,
        'attribute_family_id'  => $family->id,
        'sku'                  => 'TEE-'.Str::random(8),
        'variant_structure_id' => $structure->id,
        'super_attributes'     => [$this->sizeCode],
    ]);

    $this->configurable->values = [
        'common' => [
            'sku'      => $this->configurable->sku,
            'material' => 'stainless_steel',
        ],
        'channel_specific' => [
            'default' => ['cost' => ['EUR' => '12']],
        ],
        'channel_locale_specific' => [
            'default' => ['en_US' => ['name' => 'Parent name']],
        ],
    ];

    $this->configurable->save();
});

function createdWebhookAddedFor(string $sku): ?array
{
    $added = null;

    Http::assertSent(function (Request $request) use ($sku, &$added): bool {
        $data = $request->data();

        if (($data['event'] ?? null) !== WebhookService::EVENT_PRODUCT_CREATED || ($data['data'][0]['sku'] ?? null) !== $sku) {
            return false;
        }

        $added = $data['data'][0]['changes']['added'] ?? [];

        return true;
    });

    return $added;
}

it('sends the parent common values in the product.created webhook of a variant created from the sidebar', function (): void {
    $this->loginAsAdmin();

    $response = $this->postJson(route('admin.catalog.products.variant_node.create', $this->configurable->id), [
        'role'   => ProductType::Simple->value,
        'values' => [$this->sizeCode => $this->sizeOption],
    ])->assertOk();

    $variant = Product::findOrFail($response->json('data.id'));

    $added = createdWebhookAddedFor($variant->sku);

    expect($added['common'] ?? [])->toMatchArray([
        $this->sizeCode => $this->sizeOption,
        'sku'           => $variant->sku,
        'material'      => 'stainless_steel',
    ])
        ->and($added['channel_specific']['default']['cost']['EUR'] ?? null)->toBe('12')
        ->and($added['channel_locale_specific']['default']['en_US']['name'] ?? null)->toBe('Parent name')
        ->and($variant->fresh()->values['common'])->not->toHaveKey('material');
});

it('sends the parent common values in the product.created webhook of a variant added on the configurable edit page', function (): void {
    $this->loginAsAdmin();

    $variantSku = $this->configurable->sku.'-'.$this->sizeOption;

    $this->configurable->getTypeInstance()->update([
        'sku'      => $this->configurable->sku,
        'values'   => $this->configurable->values,
        'variants' => [
            'variant_0' => [
                'sku'    => $variantSku,
                'values' => ['common' => [$this->sizeCode => $this->sizeOption]],
            ],
        ],
    ], $this->configurable->id);

    $added = createdWebhookAddedFor($variantSku);

    expect($added['common'] ?? [])->toMatchArray([
        $this->sizeCode => $this->sizeOption,
        'sku'           => $variantSku,
        'material'      => 'stainless_steel',
    ])
        ->and($added['channel_locale_specific']['default']['en_US']['name'] ?? null)->toBe('Parent name');
});

it('keeps the product.created webhook of a product without a parent to its own values', function (): void {
    $this->loginAsAdmin();

    $data = Product::factory()->definition();
    $data['type'] = ProductType::Simple->value;

    $this->post(route('admin.catalog.products.store'), $data)->assertOk();

    $added = createdWebhookAddedFor($data['sku']);

    expect($added)->not->toHaveKey('channel_locale_specific')
        ->and($added['common'] ?? [])->not->toHaveKey('material');
});

function webhookEntryFor(string $sku, string $event): array
{
    $entry = collect(Http::recorded())
        ->map(fn (array $pair): array => $pair[0]->data())
        ->where('event', $event)
        ->flatMap(fn (array $payload): array => $payload['data'])
        ->firstWhere('sku', $sku);

    expect($entry)->not->toBeNull();

    return $entry;
}

it('identifies the configurable product a variant belongs to in created, updated and batch webhooks', function (): void {
    DB::table('webhooks')->update(['events' => json_encode([
        WebhookService::EVENT_PRODUCT_CREATED,
        WebhookService::EVENT_PRODUCT_UPDATED,
    ])]);

    $this->loginAsAdmin();

    $id = $this->postJson(route('admin.catalog.products.variant_node.create', $this->configurable->id), [
        'role'   => ProductType::Simple->value,
        'values' => [$this->sizeCode => $this->sizeOption],
    ])->assertOk()->json('data.id');

    $variant = Product::findOrFail($id);

    app(WebhookService::class)->sendDataToWebhook($variant);

    $expected = [
        'parent'           => $this->configurable->sku,
        'root_parent'      => $this->configurable->sku,
        'super_attributes' => [$this->sizeCode],
    ];

    expect(webhookEntryFor($variant->sku, WebhookService::EVENT_PRODUCT_CREATED))->toMatchArray($expected)
        ->and(webhookEntryFor($variant->sku, WebhookService::EVENT_PRODUCT_UPDATED))->toMatchArray($expected);

    Http::assertSentCount(2);

    app(WebhookService::class)->sendBatchByIds([$id]);

    Http::assertSentCount(3);

    expect(Http::recorded()->last()[0]->data()['data'][0])->toMatchArray($expected);
});

it('reports both the variant group and the configurable product of a variant in a two level structure', function (): void {
    $group = Product::factory()->create([
        'type'                => ProductType::VariantGroup->value,
        'parent_id'           => $this->configurable->id,
        'attribute_family_id' => $this->configurable->attribute_family_id,
    ]);

    $variant = Product::factory()->create([
        'type'                => ProductType::Simple->value,
        'parent_id'           => $group->id,
        'attribute_family_id' => $this->configurable->attribute_family_id,
    ]);

    app(WebhookService::class)->sendBatchCreatedByIds([$variant->id]);

    expect(webhookEntryFor($variant->sku, WebhookService::EVENT_PRODUCT_CREATED))->toMatchArray([
        'parent'           => $group->sku,
        'root_parent'      => $this->configurable->sku,
        'super_attributes' => [$this->sizeCode],
    ]);
});

it('sends a null parent for products that are not variants', function (): void {
    $simple = Product::factory()->create(['type' => ProductType::Simple->value]);

    app(WebhookService::class)->sendCreatedToWebhook($simple);
    app(WebhookService::class)->sendCreatedToWebhook($this->configurable);

    $simpleEntry = webhookEntryFor($simple->sku, WebhookService::EVENT_PRODUCT_CREATED);
    $configurableEntry = webhookEntryFor($this->configurable->sku, WebhookService::EVENT_PRODUCT_CREATED);

    expect($simpleEntry)->toHaveKey('parent', null)
        ->not->toHaveKeys(['root_parent'])
        ->not->toHaveKeys(['super_attributes'])
        ->and($configurableEntry)->toMatchArray(['parent' => null, 'super_attributes' => [$this->sizeCode]])
        ->not->toHaveKey('root_parent');
});
