<?php

namespace App\Services;

use App\Models\InventoryCategory;
use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Models\InventoryTransaction;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Bulk inventory import. import($rows, false) is a dry run that reports exactly what a real import
 * would do; import($rows, true) saves the valid rows (rows with errors are left out).
 * Locations must already exist; unknown categories are created when the import is saved.
 */
class InventoryImporter
{
    public const MAX_ROWS = 1000;

    private const CONDITIONS = ['new', 'good', 'fair', 'poor', 'damaged'];
    private const STATUSES = ['available', 'assigned', 'under_repair', 'lost', 'disposed'];

    private function key(?string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $value));
    }

    public function import(array $rows, bool $commit, int $userId): array
    {
        $categories = InventoryCategory::all();
        $locations = InventoryLocation::all();

        $findCategory = fn (string $name) => $categories->first(fn ($c) => $this->key($c->name) === $this->key($name));
        // "Administration" and "Administrations" are the same place.
        $findLocation = fn (string $name) => $locations->first(function ($l) use ($name) {
            $a = rtrim($this->key($name), 's');
            return rtrim($this->key($l->name), 's') === $a || $this->key($l->code) === $this->key($name);
        });

        $taken = InventoryItem::withTrashed()->pluck('asset_tag')->map(fn ($t) => mb_strtolower($t))->flip()->all();
        $next = $this->nextNumber();

        $report = [];
        $valid = [];
        $newCategories = [];

        foreach ($rows as $i => $raw) {
            $rowNo = (int) ($raw['_row'] ?? ($i + 2));
            $get = fn (string $k) => trim((string) ($raw[$k] ?? ''));

            $name = $get('name');
            $categoryName = $get('category');
            $locationName = $get('location');
            $errors = [];

            if ($name === '') $errors[] = 'Name is missing';
            if ($categoryName === '') $errors[] = 'Category is missing';

            $location = $locationName === '' ? null : $findLocation($locationName);
            if ($locationName === '') {
                $errors[] = 'Location is missing';
            } elseif (!$location) {
                $errors[] = "Unknown location \"{$locationName}\" (use: " . $locations->pluck('name')->implode(', ') . ')';
            }

            $quantity = $get('quantity') === '' ? 1 : (ctype_digit($get('quantity')) ? (int) $get('quantity') : 0);
            if ($quantity < 1) $errors[] = 'Quantity must be a whole number of 1 or more';

            $condition = $get('condition') === '' ? 'good' : mb_strtolower($get('condition'));
            if (!in_array($condition, self::CONDITIONS, true)) $errors[] = 'Condition must be one of: ' . implode(', ', self::CONDITIONS);

            $status = $get('status') === '' ? 'available' : str_replace(' ', '_', mb_strtolower($get('status')));
            if (!in_array($status, self::STATUSES, true)) $errors[] = 'Status must be one of: ' . implode(', ', self::STATUSES);

            $purchaseDate = null;
            if ($get('purchase_date') !== '') {
                try { $purchaseDate = Carbon::parse($get('purchase_date'))->toDateString(); }
                catch (\Throwable) { $errors[] = 'Purchase date is not a valid date'; }
            }

            $cost = null;
            if ($get('purchase_cost') !== '') {
                $clean = str_replace([',', ' '], '', $get('purchase_cost'));
                if (is_numeric($clean) && (float) $clean >= 0) $cost = (float) $clean;
                else $errors[] = 'Cost must be a number';
            }

            $tag = $get('asset_tag');
            if ($tag !== '') {
                if (isset($taken[mb_strtolower($tag)])) $errors[] = "Asset tag {$tag} is already used";
            }

            $category = $categoryName === '' ? null : $findCategory($categoryName);
            $categoryIsNew = $categoryName !== '' && !$category;

            if ($errors) {
                $report[] = ['row' => $rowNo, 'status' => 'error', 'name' => $name, 'asset_tag' => $tag, 'category' => $categoryName,
                    'location' => $locationName, 'quantity' => $quantity ?: $get('quantity'), 'condition' => $get('condition'), 'reason' => implode('; ', $errors)];
                continue;
            }

            if ($tag === '') {
                do { $tag = sprintf('ZMC-AST-%04d', $next++); } while (isset($taken[mb_strtolower($tag)]));
            }
            $taken[mb_strtolower($tag)] = true;

            if ($categoryIsNew) $newCategories[$this->key($categoryName)] = $categoryName;

            $report[] = ['row' => $rowNo, 'status' => 'new', 'name' => $name, 'asset_tag' => $tag, 'category' => $category?->name ?? $categoryName,
                'category_is_new' => $categoryIsNew, 'location' => $location->name, 'quantity' => $quantity, 'unit' => $get('unit') ?: 'unit',
                'condition' => $condition, 'status_value' => $status, 'reason' => null];

            $valid[] = [
                'asset_tag' => $tag, 'name' => $name, 'description' => $get('description') ?: null,
                'category_name' => $category?->name ?? $categoryName, 'location_id' => $location->id,
                'supplier_name' => $get('supplier_name') ?: null, 'purchase_date' => $purchaseDate, 'purchase_cost' => $cost,
                'quantity' => $quantity, 'unit' => $get('unit') ?: 'unit', 'condition' => $condition, 'status' => $status,
                'serial_number' => $get('serial_number') ?: null, 'notes' => $get('notes') ?: null,
            ];
        }

        if ($commit && $valid) {
            DB::transaction(function () use ($valid, $userId) {
                $byKey = InventoryCategory::all()->keyBy(fn ($c) => $this->key($c->name));
                foreach ($valid as $data) {
                    $key = $this->key($data['category_name']);
                    $category = $byKey[$key] ?? ($byKey[$key] = InventoryCategory::create(['name' => $data['category_name'], 'code' => $this->categoryCode($data['category_name'])]));
                    unset($data['category_name']);

                    $item = InventoryItem::create($data + ['category_id' => $category->id, 'created_by' => $userId, 'updated_by' => $userId]);
                    InventoryTransaction::create([
                        'inventory_item_id' => $item->id, 'transaction_type' => 'received', 'to_location_id' => $item->location_id,
                        'to_user_id' => null, 'quantity' => $item->quantity, 'condition' => $item->condition,
                        'remarks' => 'Bulk import', 'transaction_date' => now(), 'recorded_by' => $userId,
                    ]);
                }
            });
        }

        $created = count($valid);

        return [
            'dry_run' => !$commit,
            'created' => $created,
            'skipped' => count($report) - $created,
            'new_categories' => array_values($newCategories),
            'rows' => $report,
        ];
    }

    private function categoryCode(string $name): string
    {
        $base = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name), 0, 6)) ?: 'CAT';
        $code = $base;
        for ($n = 2; InventoryCategory::where('code', $code)->exists(); $n++) {
            $code = $base . $n;
        }
        return $code;
    }

    private function nextNumber(): int
    {
        $max = 0;
        foreach (InventoryItem::withTrashed()->where('asset_tag', 'like', 'ZMC-AST-%')->pluck('asset_tag') as $tag) {
            if (preg_match('/^ZMC-AST-(\d+)$/', $tag, $m)) $max = max($max, (int) $m[1]);
        }
        return $max + 1;
    }
}
