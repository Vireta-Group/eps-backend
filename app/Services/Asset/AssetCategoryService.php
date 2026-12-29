<?php

namespace App\Services\Asset;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\User;
use App\Services\Asset\Concerns\AssetHelpers;
use Illuminate\Support\Collection;

class AssetCategoryService
{
    use AssetHelpers;

    /**
     * Default asset category hierarchy (top-level groups and sub-categories)
     * with default depreciation setup from the requirements document.
     *
     * @return array<int, array<string, mixed>>
     */
    public function defaultCategories(): array
    {
        return [
            [
                'code' => 'BLD', 'name' => 'Building', 'icon' => 'building', 'color' => '#607d8b',
                'method' => AssetCategory::METHOD_SLM, 'rate' => 2.5, 'life' => 40, 'sort' => 5,
            ],
            [
                'code' => 'FUR', 'name' => 'Furniture & Fixture', 'icon' => 'chair', 'color' => '#8d6e63',
                'method' => AssetCategory::METHOD_SLM, 'rate' => 10, 'life' => 10, 'sort' => 10,
                'children' => [
                    [
                        'code' => 'CLF', 'name' => 'Classroom Furniture', 'sort' => 10,
                        'children' => [
                            ['code' => 'SDC', 'name' => 'Student Desk & Chair'],
                            ['code' => 'TDC', 'name' => 'Teacher Desk & Chair'],
                            ['code' => 'WBB', 'name' => 'Whiteboard & Blackboard'],
                            ['code' => 'NTB', 'name' => 'Notice Board'],
                            ['code' => 'BKS', 'name' => 'Bookshelf'],
                        ],
                    ],
                    [
                        'code' => 'OFN', 'name' => 'Office Furniture', 'sort' => 20,
                        'children' => [
                            ['code' => 'ODC', 'name' => 'Office Desk & Chair'],
                            ['code' => 'FLC', 'name' => 'Filing Cabinet'],
                            ['code' => 'MTT', 'name' => 'Meeting Table'],
                            ['code' => 'SFA', 'name' => 'Sofa Set'],
                            ['code' => 'RCP', 'name' => 'Reception Counter'],
                        ],
                    ],
                    [
                        'code' => 'LBF', 'name' => 'Lab Furniture', 'sort' => 30,
                        'children' => [
                            ['code' => 'LBT', 'name' => 'Lab Table'],
                            ['code' => 'LBS', 'name' => 'Lab Stool'],
                            ['code' => 'CHC', 'name' => 'Chemical Cabinet'],
                        ],
                    ],
                    [
                        'code' => 'HSF', 'name' => 'Hostel Furniture', 'sort' => 40,
                        'children' => [
                            ['code' => 'BFM', 'name' => 'Bed Frame & Mattress'],
                            ['code' => 'WRD', 'name' => 'Wardrobe'],
                            ['code' => 'SDT', 'name' => 'Study Table'],
                            ['code' => 'LKR', 'name' => 'Locker'],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'ITE', 'name' => 'Computer & IT Equipment', 'icon' => 'computer', 'color' => '#1e88e5',
                'method' => AssetCategory::METHOD_WDV, 'rate' => 25, 'life' => 5, 'sort' => 20,
                'children' => [
                    ['code' => 'DTC', 'name' => 'Desktop Computer (CPU, Monitor, Keyboard, Mouse)'],
                    ['code' => 'LPT', 'name' => 'Laptop'],
                    ['code' => 'TBT', 'name' => 'Tablet'],
                    ['code' => 'PRN', 'name' => 'Printer (Laser, Inkjet, Thermal)'],
                    ['code' => 'SCN', 'name' => 'Scanner'],
                    ['code' => 'PRJ', 'name' => 'Projector'],
                    ['code' => 'IWB', 'name' => 'Interactive Whiteboard'],
                    ['code' => 'STV', 'name' => 'Smart TV'],
                    ['code' => 'RTR', 'name' => 'Router & Switch'],
                    ['code' => 'UPS', 'name' => 'UPS'],
                    ['code' => 'SVR', 'name' => 'Server'],
                    ['code' => 'CCT', 'name' => 'IP Camera (CCTV)'],
                    ['code' => 'BIM', 'name' => 'Biometric Device'],
                    ['code' => 'BCS', 'name' => 'Barcode Scanner'],
                    ['code' => 'NCI', 'name' => 'Network Cable & Infrastructure'],
                ],
            ],
            [
                'code' => 'OFE', 'name' => 'Office Equipment', 'icon' => 'printer', 'color' => '#6d4c41',
                'method' => AssetCategory::METHOD_SLM, 'rate' => 10, 'life' => 5, 'sort' => 30,
                'children' => [
                    ['code' => 'PHC', 'name' => 'Photocopier'],
                    ['code' => 'FAX', 'name' => 'Fax Machine'],
                    ['code' => 'TEL', 'name' => 'Telephone & Intercom'],
                    ['code' => 'CAL', 'name' => 'Calculator'],
                    ['code' => 'PSR', 'name' => 'Paper Shredder'],
                    ['code' => 'BND', 'name' => 'Binding Machine'],
                    ['code' => 'LAM', 'name' => 'Laminator'],
                    ['code' => 'POS', 'name' => 'Cash Register/POS Machine'],
                ],
            ],
            [
                'code' => 'LAB', 'name' => 'Laboratory Equipment', 'icon' => 'flask', 'color' => '#00897b',
                'method' => AssetCategory::METHOD_SLM, 'rate' => 15, 'life' => 6.67, 'sort' => 40,
                'children' => [
                    [
                        'code' => 'PHL', 'name' => 'Physics Lab', 'sort' => 10,
                        'children' => [
                            ['code' => 'OSC', 'name' => 'Oscilloscope'],
                            ['code' => 'PWS', 'name' => 'Power Supply'],
                            ['code' => 'MSI', 'name' => 'Measuring Instruments'],
                        ],
                    ],
                    [
                        'code' => 'CHL', 'name' => 'Chemistry Lab', 'sort' => 20,
                        'children' => [
                            ['code' => 'GLW', 'name' => 'Glassware (Grouped)'],
                            ['code' => 'BLN', 'name' => 'Balance/Scale'],
                            ['code' => 'BSB', 'name' => 'Bunsen Burner'],
                            ['code' => 'CTF', 'name' => 'Centrifuge'],
                        ],
                    ],
                    [
                        'code' => 'BIL', 'name' => 'Biology Lab', 'sort' => 30,
                        'children' => [
                            ['code' => 'MCR', 'name' => 'Microscope'],
                            ['code' => 'SPJ', 'name' => 'Specimen Jars'],
                            ['code' => 'DSK', 'name' => 'Dissection Kit'],
                        ],
                    ],
                    [
                        'code' => 'CML', 'name' => 'Computer Lab', 'sort' => 40,
                        'children' => [
                            ['code' => 'ECI', 'name' => 'Each Computer (Individually)'],
                            ['code' => 'CLP', 'name' => 'Printer'],
                            ['code' => 'CLS', 'name' => 'Server'],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'AVE', 'name' => 'Audio-Visual Equipment', 'icon' => 'projector', 'color' => '#5e35b1',
                'method' => AssetCategory::METHOD_SLM, 'rate' => 20, 'life' => 5, 'sort' => 50,
                'children' => [
                    ['code' => 'MSS', 'name' => 'Microphone & Speaker System'],
                    ['code' => 'PAS', 'name' => 'PA System'],
                    ['code' => 'VDC', 'name' => 'Video Camera'],
                    ['code' => 'DGC', 'name' => 'Digital Camera'],
                    ['code' => 'AUM', 'name' => 'Audio Mixer'],
                    ['code' => 'AMP', 'name' => 'Amplifier'],
                    ['code' => 'REC', 'name' => 'Recording Equipment'],
                ],
            ],
            [
                'code' => 'SPE', 'name' => 'Sports Equipment', 'icon' => 'trophy', 'color' => '#43a047',
                'method' => AssetCategory::METHOD_SLM, 'rate' => 25, 'life' => 4, 'sort' => 60,
                'children' => [
                    [
                        'code' => 'ODS', 'name' => 'Outdoor Sports', 'sort' => 10,
                        'children' => [
                            ['code' => 'FTB', 'name' => 'Football'],
                            ['code' => 'CBB', 'name' => 'Cricket Bat & Ball'],
                            ['code' => 'BKH', 'name' => 'Basketball Hoop'],
                            ['code' => 'VBN', 'name' => 'Volleyball Net'],
                            ['code' => 'ATH', 'name' => 'Athletic Equipment'],
                        ],
                    ],
                    [
                        'code' => 'INS', 'name' => 'Indoor Sports', 'sort' => 20,
                        'children' => [
                            ['code' => 'TTT', 'name' => 'Table Tennis Table'],
                            ['code' => 'CHS', 'name' => 'Chess Set'],
                            ['code' => 'CRB', 'name' => 'Carrom Board'],
                            ['code' => 'GYM', 'name' => 'Gym Equipment'],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'VEH', 'name' => 'Vehicles', 'icon' => 'bus', 'color' => '#3949ab',
                'method' => AssetCategory::METHOD_WDV, 'rate' => 20, 'life' => 8, 'sort' => 70,
                'children' => [
                    ['code' => 'BUS', 'name' => 'School Bus'],
                    ['code' => 'MBS', 'name' => 'Microbus'],
                    ['code' => 'CAR', 'name' => 'Car'],
                    ['code' => 'MTC', 'name' => 'Motorcycle'],
                    ['code' => 'BIC', 'name' => 'Bicycle'],
                    ['code' => 'GNV', 'name' => 'Generator Van'],
                ],
            ],
            [
                'code' => 'MED', 'name' => 'Medical Equipment', 'icon' => 'heart', 'color' => '#e53935',
                'method' => AssetCategory::METHOD_SLM, 'rate' => 15, 'life' => 6.67, 'sort' => 80,
                'children' => [
                    ['code' => 'BST', 'name' => 'Bed & Stretcher'],
                    ['code' => 'BPM', 'name' => 'Blood Pressure Machine'],
                    ['code' => 'THM', 'name' => 'Thermometer'],
                    ['code' => 'WGS', 'name' => 'Weighing Scale'],
                    ['code' => 'HTM', 'name' => 'Height Meter'],
                    ['code' => 'FAC', 'name' => 'First Aid Cabinet'],
                    ['code' => 'WCH', 'name' => 'Wheelchair'],
                    ['code' => 'NEB', 'name' => 'Nebulizer'],
                ],
            ],
            [
                'code' => 'MUS', 'name' => 'Musical Instruments', 'icon' => 'music', 'color' => '#f4511e',
                'method' => AssetCategory::METHOD_SLM, 'rate' => 10, 'life' => 10, 'sort' => 90,
                'children' => [
                    ['code' => 'HRM', 'name' => 'Harmonium'],
                    ['code' => 'TBL', 'name' => 'Tabla'],
                    ['code' => 'GTR', 'name' => 'Guitar'],
                    ['code' => 'VLN', 'name' => 'Violin'],
                    ['code' => 'PNO', 'name' => 'Piano/Keyboard'],
                    ['code' => 'FLT', 'name' => 'Flute'],
                    ['code' => 'CIN', 'name' => 'Custom Instrument'],
                ],
            ],
            [
                'code' => 'KIT', 'name' => 'Kitchen Equipment', 'icon' => 'kitchen', 'color' => '#fb8c00',
                'method' => AssetCategory::METHOD_SLM, 'rate' => 10, 'life' => 10, 'sort' => 100,
                'children' => [
                    ['code' => 'IOV', 'name' => 'Industrial Oven'],
                    ['code' => 'RFG', 'name' => 'Refrigerator'],
                    ['code' => 'GSB', 'name' => 'Gas Burner'],
                    ['code' => 'CKU', 'name' => 'Cooking Utensils (Grouped)'],
                    ['code' => 'FSC', 'name' => 'Food Storage Container'],
                ],
            ],
        ];
    }

    /**
     * Lazily seed the default category hierarchy for a tenant (idempotent per code).
     */
    public function ensureDefaults(string $tenantId, ?User $actor = null): void
    {
        foreach ($this->defaultCategories() as $group) {
            $parent = $this->seedCategory($tenantId, $group, null, $actor);
            foreach ($group['children'] ?? [] as $child) {
                $childRow = $this->seedCategory($tenantId, $child, $parent->id, $actor, $group);
                foreach ($child['children'] ?? [] as $leaf) {
                    $this->seedCategory($tenantId, $leaf, $childRow->id, $actor, $group);
                }
            }
        }
    }

    protected function seedCategory(string $tenantId, array $def, ?string $parentId, ?User $actor, ?array $inherit = null): AssetCategory
    {
        $method = $def['method'] ?? $inherit['method'] ?? AssetCategory::METHOD_SLM;
        $rate = $def['rate'] ?? $inherit['rate'] ?? 10;
        $life = $def['life'] ?? $inherit['life'] ?? 10;

        return AssetCategory::firstOrCreate(
            ['tenant_id' => $tenantId, 'code' => $def['code']],
            [
                'parent_id' => $parentId,
                'name_en' => $def['name'],
                'depreciation_rate' => $rate,
                'depreciation_method' => $method,
                'useful_life_years' => $life,
                'min_asset_value' => 0,
                'icon' => $def['icon'] ?? null,
                'color' => $def['color'] ?? null,
                'status' => AssetCategory::STATUS_ACTIVE,
                'is_default' => true,
                'sort_order' => $def['sort'] ?? 0,
                'created_by' => $actor?->id,
                'updated_by' => $actor?->id,
            ]
        );
    }

    public function meta(string $tenantId): array
    {
        $this->ensureDefaults($tenantId);

        return [
            'feature' => 'Asset Categories',
            'depreciation_methods' => $this->keyOptions(AssetCategory::METHODS),
            'statuses' => $this->keyOptions(AssetCategory::STATUSES),
            'default_rates' => [
                ['category' => 'Building', 'method' => AssetCategory::METHOD_SLM, 'rate' => 2.5],
                ['category' => 'Furniture', 'method' => AssetCategory::METHOD_SLM, 'rate' => 10],
                ['category' => 'Computer/IT', 'method' => AssetCategory::METHOD_WDV, 'rate' => 25],
                ['category' => 'Vehicle', 'method' => AssetCategory::METHOD_WDV, 'rate' => 20],
                ['category' => 'Lab Equipment', 'method' => AssetCategory::METHOD_SLM, 'rate' => 15],
                ['category' => 'Audio/Visual', 'method' => AssetCategory::METHOD_SLM, 'rate' => 20],
                ['category' => 'Sports Equipment', 'method' => AssetCategory::METHOD_SLM, 'rate' => 25],
                ['category' => 'Medical Equipment', 'method' => AssetCategory::METHOD_SLM, 'rate' => 15],
            ],
            'stats' => [
                'total_categories' => AssetCategory::where('tenant_id', $tenantId)->count(),
                'active_categories' => AssetCategory::where('tenant_id', $tenantId)->where('status', AssetCategory::STATUS_ACTIVE)->count(),
                'top_level_categories' => AssetCategory::where('tenant_id', $tenantId)->whereNull('parent_id')->count(),
            ],
        ];
    }

    public function index(string $tenantId, array $filters = []): array
    {
        $this->ensureDefaults($tenantId);

        $query = AssetCategory::where('tenant_id', $tenantId)
            ->with('parent:id,name_en,code')
            ->withCount(['assets as total_assets'])
            ->withCount(['assets as active_assets' => fn ($q) => $q->where('status', Asset::STATUS_ACTIVE)])
            ->withSum('assets as total_value', 'purchase_price')
            ->withSum('assets as net_book_value', 'current_book_value');

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('name_en', 'ilike', "%{$search}%")
                    ->orWhere('name_bn', 'ilike', "%{$search}%")
                    ->orWhere('code', 'ilike', "%{$search}%");
            });
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['parent_id']) && $filters['parent_id'] !== '') {
            $filters['parent_id'] === 'root'
                ? $query->whereNull('parent_id')
                : $query->where('parent_id', $filters['parent_id']);
        }

        $categories = $query->orderBy('sort_order')->orderBy('name_en')->get();
        $payloads = $categories->map(fn (AssetCategory $c) => $this->payload($c, true))->values()->all();

        $byParent = [];
        foreach ($payloads as $row) {
            $byParent[$row['parent_id'] ?? 'root'][] = $row;
        }
        $attachChildren = function (array $node, array $byParent) use (&$attachChildren): array {
            $node['children'] = array_map(
                fn ($child) => $attachChildren($child, $byParent),
                $byParent[$node['id']] ?? []
            );

            return $node;
        };
        $tree = array_map(
            fn ($root) => $attachChildren($root, $byParent),
            $byParent['root'] ?? []
        );

        return [
            'categories' => $payloads,
            'tree' => $tree,
            'total' => count($payloads),
        ];
    }

    public function show(string $tenantId, string $id): array
    {
        $this->ensureDefaults($tenantId);
        $category = $this->findAssetCategory($tenantId, $id);
        $category->load('parent:id,name_en,code')
            ->loadCount(['assets as total_assets'])
            ->loadCount(['assets as active_assets' => fn ($q) => $q->where('status', Asset::STATUS_ACTIVE)])
            ->loadSum('assets as total_value', 'purchase_price')
            ->loadSum('assets as net_book_value', 'current_book_value');

        $payload = $this->payload($category, true);
        $payload['children'] = AssetCategory::where('tenant_id', $tenantId)
            ->where('parent_id', $category->id)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (AssetCategory $c) => $this->payload($c, true))
            ->values()
            ->all();
        $payload['stats'] = $this->stats($tenantId, $category->id);

        return $payload;
    }

    public function create(string $tenantId, array $data, User $actor): array
    {
        $this->ensureDefaults($tenantId, $actor);
        $name = trim((string) ($data['name_en'] ?? ''));
        if ($name === '') {
            $this->fail('name_en', 'Category name is required.');
        }
        $code = strtoupper(trim((string) ($data['code'] ?? '')));
        if (! preg_match('/^[A-Z]{3,4}$/', $code)) {
            $this->fail('code', 'Category code must contain 3 to 4 letters.');
        }
        if (AssetCategory::where('tenant_id', $tenantId)->where('code', $code)->exists()) {
            $this->fail('code', 'Category code already exists.');
        }
        $parentId = $data['parent_id'] ?? null;
        if ($parentId) {
            $this->findAssetCategory($tenantId, $parentId);
        }
        $method = $data['depreciation_method'] ?? AssetCategory::METHOD_SLM;
        if (! array_key_exists($method, AssetCategory::METHODS)) {
            $this->fail('depreciation_method', 'Depreciation method must be SLM or WDV.');
        }
        $this->assertCategoryNumbers($data);

        $category = AssetCategory::create([
            'tenant_id' => $tenantId,
            'parent_id' => $parentId,
            'name_en' => $name,
            'name_bn' => isset($data['name_bn']) ? trim((string) $data['name_bn']) ?: null : null,
            'code' => $code,
            'depreciation_rate' => round((float) ($data['depreciation_rate'] ?? 0), 2),
            'depreciation_method' => $method,
            'useful_life_years' => isset($data['useful_life_years']) && $data['useful_life_years'] !== null ? round((float) $data['useful_life_years'], 2) : null,
            'min_asset_value' => round((float) ($data['min_asset_value'] ?? 0), 2),
            'icon' => isset($data['icon']) ? trim((string) $data['icon']) ?: null : null,
            'color' => isset($data['color']) ? trim((string) $data['color']) ?: null : null,
            'status' => $data['status'] ?? AssetCategory::STATUS_ACTIVE,
            'is_default' => false,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        $this->assetLogAudit($tenantId, $actor, 'asset_category_created', 'asset_category', $category->id, null, $category->only([
            'name_en', 'name_bn', 'code', 'parent_id', 'depreciation_rate', 'depreciation_method', 'useful_life_years', 'min_asset_value', 'status',
        ]));

        return $this->show($tenantId, $category->id);
    }

    public function update(string $tenantId, string $id, array $data, User $actor): array
    {
        $category = $this->findAssetCategory($tenantId, $id);
        $old = $category->only([
            'name_en', 'name_bn', 'code', 'parent_id', 'depreciation_rate', 'depreciation_method', 'useful_life_years', 'min_asset_value', 'icon', 'color', 'status', 'sort_order',
        ]);
        $updates = [];

        if (array_key_exists('name_en', $data)) {
            $name = trim((string) $data['name_en']);
            if ($name === '') {
                $this->fail('name_en', 'Category name is required.');
            }
            $updates['name_en'] = $name;
        }
        if (array_key_exists('name_bn', $data)) {
            $updates['name_bn'] = $data['name_bn'] !== null ? trim((string) $data['name_bn']) ?: null : null;
        }
        if (array_key_exists('code', $data)) {
            $code = strtoupper(trim((string) $data['code']));
            if (! preg_match('/^[A-Z]{3,4}$/', $code)) {
                $this->fail('code', 'Category code must contain 3 to 4 letters.');
            }
            if (AssetCategory::where('tenant_id', $tenantId)->where('code', $code)->where('id', '!=', $category->id)->exists()) {
                $this->fail('code', 'Category code already exists.');
            }
            if ($category->assets()->exists() && $code !== $category->code) {
                $this->fail('code', 'Category code cannot be changed after assets are registered under it.');
            }
            $updates['code'] = $code;
        }
        if (array_key_exists('parent_id', $data)) {
            $parentId = $data['parent_id'];
            if ($parentId !== null) {
                if ($parentId === $category->id) {
                    $this->fail('parent_id', 'A category cannot be its own parent.');
                }
                $this->findAssetCategory($tenantId, $parentId);
                if ($this->isDescendantCategory($tenantId, $parentId, $category->id)) {
                    $this->fail('parent_id', 'Parent category cannot be a descendant of this category.');
                }
            }
            $updates['parent_id'] = $parentId;
        }
        if (array_key_exists('depreciation_method', $data)) {
            if (! array_key_exists($data['depreciation_method'], AssetCategory::METHODS)) {
                $this->fail('depreciation_method', 'Depreciation method must be SLM or WDV.');
            }
            $updates['depreciation_method'] = $data['depreciation_method'];
        }
        $this->assertCategoryNumbers($data);
        foreach (['depreciation_rate', 'useful_life_years', 'min_asset_value'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field] !== null ? round((float) $data[$field], 2) : null;
            }
        }
        foreach (['icon', 'color'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field] !== null ? trim((string) $data[$field]) ?: null : null;
            }
        }
        if (array_key_exists('status', $data)) {
            if (! array_key_exists($data['status'], AssetCategory::STATUSES)) {
                $this->fail('status', 'Status must be active or inactive.');
            }
            $updates['status'] = $data['status'];
        }
        if (array_key_exists('sort_order', $data)) {
            $updates['sort_order'] = (int) $data['sort_order'];
        }
        $updates['updated_by'] = $actor->id;

        $category->update($updates);
        $this->assetLogAudit($tenantId, $actor, 'asset_category_updated', 'asset_category', $category->id, $old, $category->fresh()->only([
            'name_en', 'name_bn', 'code', 'parent_id', 'depreciation_rate', 'depreciation_method', 'useful_life_years', 'min_asset_value', 'icon', 'color', 'status', 'sort_order',
        ]));

        return $this->show($tenantId, $category->id);
    }

    public function delete(string $tenantId, string $id, User $actor): array
    {
        $category = $this->findAssetCategory($tenantId, $id);
        if ($category->assets()->exists()) {
            $this->fail('category', 'Assets are registered under this category, so it cannot be deleted.');
        }
        if ($category->children()->exists()) {
            $this->fail('category', 'Category has sub-categories and cannot be deleted.');
        }
        $snapshot = $category->only(['name_en', 'code', 'parent_id']);
        $category->delete();
        $this->assetLogAudit($tenantId, $actor, 'asset_category_deleted', 'asset_category', $id, $snapshot, null);

        return ['deleted' => true, 'id' => $id];
    }

    public function stats(string $tenantId, string $id): array
    {
        $category = $this->findAssetCategory($tenantId, $id);
        $assets = Asset::where('tenant_id', $tenantId)->where('category_id', $category->id);
        $totalAssets = (clone $assets)->count();
        $totalValue = round((float) (clone $assets)->sum('purchase_price'), 2);
        $activeCount = (clone $assets)->where('status', Asset::STATUS_ACTIVE)->count();
        $purchaseCount = (clone $assets)->whereNotNull('purchase_date')->count();
        $netBookValue = round((float) (clone $assets)->sum('current_book_value'), 2);
        $statusCounts = (clone $assets)
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status')
            ->map(fn ($count) => (int) $count)
            ->all();

        return [
            'category_id' => $category->id,
            'category_name' => $category->name_en,
            'total_assets' => $totalAssets,
            'total_value' => $totalValue,
            'active_count' => $activeCount,
            'purchase_count' => $purchaseCount,
            'total_purchase_value' => $totalValue,
            'net_book_value' => $netBookValue,
            'accumulated_depreciation' => round(max(0.0, $totalValue - $netBookValue), 2),
            'status_counts' => $statusCounts,
        ];
    }

    protected function assertCategoryNumbers(array $data): void
    {
        if (array_key_exists('depreciation_rate', $data) && $data['depreciation_rate'] !== null) {
            $rate = (float) $data['depreciation_rate'];
            if ($rate < 0 || $rate > 100) {
                $this->fail('depreciation_rate', 'Depreciation rate must be between 0 and 100.');
            }
        }
        if (array_key_exists('useful_life_years', $data) && $data['useful_life_years'] !== null) {
            if ((float) $data['useful_life_years'] <= 0) {
                $this->fail('useful_life_years', 'Useful life must be greater than zero.');
            }
        }
        if (array_key_exists('min_asset_value', $data) && $data['min_asset_value'] !== null) {
            if ((float) $data['min_asset_value'] < 0) {
                $this->fail('min_asset_value', 'Minimum asset value cannot be negative.');
            }
        }
    }

    protected function isDescendantCategory(string $tenantId, string $candidateId, string $ancestorId): bool
    {
        $current = AssetCategory::where('tenant_id', $tenantId)->find($candidateId);
        $guard = 0;
        while ($current && $guard < 50) {
            if ($current->parent_id === $ancestorId) {
                return true;
            }
            if (! $current->parent_id) {
                return false;
            }
            $current = AssetCategory::where('tenant_id', $tenantId)->find($current->parent_id);
            $guard++;
        }

        return false;
    }

    protected function payload(AssetCategory $category, bool $withStats = false): array
    {
        $data = [
            'id' => $category->id,
            'parent_id' => $category->parent_id,
            'parent_name' => $category->relationLoaded('parent') ? $category->parent?->name_en : null,
            'name_en' => $category->name_en,
            'name_bn' => $category->name_bn,
            'code' => $category->code,
            'depreciation_rate' => (float) $category->depreciation_rate,
            'depreciation_method' => $category->depreciation_method,
            'depreciation_method_label' => AssetCategory::METHODS[$category->depreciation_method] ?? $category->depreciation_method,
            'useful_life_years' => $category->useful_life_years !== null ? (float) $category->useful_life_years : null,
            'min_asset_value' => (float) $category->min_asset_value,
            'icon' => $category->icon,
            'color' => $category->color,
            'status' => $category->status,
            'status_label' => AssetCategory::STATUSES[$category->status] ?? $category->status,
            'is_default' => (bool) $category->is_default,
            'sort_order' => (int) $category->sort_order,
        ];

        if ($withStats) {
            $data['total_assets'] = (int) ($category->total_assets ?? $category->assets_count ?? 0);
            $data['total_value'] = round((float) ($category->total_value ?? 0), 2);
            $data['active_count'] = (int) ($category->active_assets ?? 0);
            $data['active_assets'] = (int) ($category->active_assets ?? 0);
            $data['net_book_value'] = round((float) ($category->net_book_value ?? 0), 2);
        }

        return $data;
    }
}
