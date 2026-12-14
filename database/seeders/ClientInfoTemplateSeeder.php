<?php

namespace Database\Seeders;

use App\Services\ClientInfo\DefaultClientInfoTemplateSetup;
use Illuminate\Database\Seeder;

class ClientInfoTemplateSeeder extends Seeder
{
    public function run(): void
    {
        app(DefaultClientInfoTemplateSetup::class)->ensureReferenceTemplates();
    }
}
