<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     *
     * The three seeders run in dependency order: reference data first,
     * since the demo rows point at its regions and sectors, then the
     * agency's own accounts and employers, then the job seekers that hang
     * off them.
     *
     * Laravel's scaffolded test user is gone: it was created through a
     * factory rather than updateOrCreate, so a second `db:seed` died on a
     * duplicate email and took every seeder after it down with it.
     */
    public function run(): void
    {
        $this->call([
            ReferenceDataSeeder::class,
            DemoDataSeeder::class,
            SeekerDataSeeder::class,
        ]);
    }
}
