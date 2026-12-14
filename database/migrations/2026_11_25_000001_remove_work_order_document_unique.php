<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_order_documents', function (Blueprint $table) {
            $table->index('work_order_id', 'work_order_documents_work_order_id_index');
            $table->dropUnique('work_order_document_unique');
        });
    }

    public function down(): void
    {
        Schema::table('work_order_documents', function (Blueprint $table) {
            $table->unique(['work_order_id', 'master_document_id'], 'work_order_document_unique');
            $table->dropIndex('work_order_documents_work_order_id_index');
        });
    }
};
