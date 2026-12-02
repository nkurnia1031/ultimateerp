<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('contact_identity_merges')) {
            Schema::create('contact_identity_merges', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('business_id')->index();
                $table->string('normalized_identity', 191);
                $table->char('identity_hash', 64);
                $table->unsignedInteger('canonical_contact_id');
                $table->json('contact_ids');
                $table->json('profile_conflicts')->nullable();
                $table->string('status', 20)->default('applied')->index();
                $table->text('backup_reference');
                $table->decimal('before_canonical_balance', 22, 4)->nullable();
                $table->decimal('after_canonical_balance', 22, 4)->nullable();
                $table->unsignedInteger('reference_change_count')->default(0);
                $table->timestamp('applied_at')->nullable();
                $table->timestamp('reverted_at')->nullable();
                $table->text('rollback_backup_reference')->nullable();
                $table->timestamps();

                $table->index(['business_id', 'identity_hash'], 'contact_identity_merge_identity_idx');
            });
        }

        if (! Schema::hasTable('contact_identity_merge_before_images')) {
            Schema::create('contact_identity_merge_before_images', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('merge_id');
                $table->string('record_type', 32);
                $table->string('table_name', 191);
                $table->longText('row_key');
                $table->longText('before_data');
                $table->longText('after_data')->nullable();
                $table->timestamps();

                $table->foreign('merge_id', 'contact_identity_before_image_merge_fk')
                    ->references('id')->on('contact_identity_merges')
                    ->onDelete('restrict');
                $table->index(['merge_id', 'record_type'], 'contact_identity_before_image_merge_type_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('contact_identity_merges') && DB::table('contact_identity_merges')->exists()) {
            throw new RuntimeException('Cannot drop Contact identity merge audit tables while merge records exist.');
        }
        Schema::dropIfExists('contact_identity_merge_before_images');
        Schema::dropIfExists('contact_identity_merges');
    }
};
