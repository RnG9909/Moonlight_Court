<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class VisibilitySeeder extends Seeder
{
    public function run(): void
    {
        $visibilities = [
            'public',
            'password protected',
            'private',
        ];

        foreach ($visibilities as $name) {
            DB::table('visibilities')->updateOrInsert(
                ['name' => $name],
                ['updated_at' => now()]
            );
        }
    }
}
