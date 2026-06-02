<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class GenreSeeder extends Seeder
{
    public function run(): void
    {
        $genres = [
            'Action',
            'Advanture',
            'Ancient',
            'BL',
            'Comedy',
            'Contemporary',
            'Drama',
            'Fantasy',
            'GL',
            'Harem',
            'Historical',
            'Horror',
            'Modern',
            'Mystery',
            'Phycological',
            'Romance',
            'School Life',
            'Sci-Fi',
            'Slice of Life',
            'Smut',
        ];

        foreach ($genres as $name) {
            DB::table('genres')->updateOrInsert(
                ['slug' => Str::slug($name)],
                ['name' => $name, 'updated_at' => now()]
            );
        }
    }
}
