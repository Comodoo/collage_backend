<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The places assets are kept: Library, Administration, Skill Lab and Compound Lab (others stay). */
return new class extends Migration
{
    private const LOCATIONS = [
        ['Library', 'LIB'],
        ['Administration', 'ADMIN'],
        ['Skill Lab', 'SKILL-LAB'],
        ['Compound Lab', 'COMPOUND-LAB'],
    ];

    public function up(): void
    {
        foreach (self::LOCATIONS as [$name, $code]) {
            $exists = DB::table('inventory_locations')
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->orWhere('code', $code)
                ->exists();
            if (!$exists) {
                DB::table('inventory_locations')->insert([
                    'name' => $name, 'code' => $code, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Locations may already hold assets, so they are left in place.
    }
};
