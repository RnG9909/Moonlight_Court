<?php

namespace Database\Seeders;

use App\Models\Chapter;
use App\Models\Story;
use App\Models\StoryMeta;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StatusSeeder extends Seeder
{
    public function run(): void
    {
        $statuses = [
            ['name' => 'draft',          'model_name' => Story::class],
            ['name' => 'pending review', 'model_name' => Story::class],
            ['name' => 'unlisted',       'model_name' => Story::class],
            ['name' => 'scheduled',      'model_name' => Story::class],
            ['name' => 'published',      'model_name' => Story::class],

            ['name' => 'ongoing',   'model_name' => StoryMeta::class],
            ['name' => 'completed', 'model_name' => StoryMeta::class],
            ['name' => 'oneshot',   'model_name' => StoryMeta::class],
            ['name' => 'hiatus',    'model_name' => StoryMeta::class],
            ['name' => 'canceled',  'model_name' => StoryMeta::class],

            // Chapters reuse the same lifecycle as stories. The 'scheduled'
            // state is essential here — Fictioneer authors typically queue
            // tens of chapters with future publish dates and the bulk of a
            // realistic import lives in this state, not in draft or published.
            ['name' => 'draft',          'model_name' => Chapter::class],
            ['name' => 'pending review', 'model_name' => Chapter::class],
            ['name' => 'unlisted',       'model_name' => Chapter::class],
            ['name' => 'scheduled',      'model_name' => Chapter::class],
            ['name' => 'published',      'model_name' => Chapter::class],
        ];

        foreach ($statuses as $status) {
            DB::table('statuses')->updateOrInsert(
                ['name' => $status['name'], 'model_name' => $status['model_name']],
                ['updated_at' => now()]
            );
        }
    }
}
