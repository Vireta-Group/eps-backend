<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 11 (Library Management) — Section 1: Book Catalog.
     * Import batches, custom categories (hierarchy), tags, shelves
     * (Section → Row → Shelf → Position), books (ISBN/Dewey/auto-fill),
     * authors/editors/translators, category/tag pivots, physical copies
     * (accession, source, condition, status, location, barcode/QR) and
     * copy history.
     */
    public function up(): void
    {
        // ── Bulk Import Batch (summary, error report, rollback) ─────
        Schema::create('library_import_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20)->default('books'); // books
            $table->string('original_filename', 255)->nullable();
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('imported_rows')->default(0);
            $table->unsignedInteger('failed_rows')->default(0);
            $table->string('status', 20)->default('processing'); // processing|completed|failed|rolled_back
            $table->jsonb('summary')->nullable();
            $table->jsonb('error_report')->nullable();
            $table->jsonb('imported_book_ids')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestampTz('rolled_back_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'created_at']);
        });

        // ── Custom Category (Main → Sub → Sub-sub) ──────────────────
        Schema::create('library_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('parent_id')->nullable()->constrained('library_categories')->nullOnDelete();
            $table->string('name_bn', 150)->nullable();
            $table->string('name_en', 150);
            $table->text('description')->nullable();
            $table->integer('display_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'parent_id', 'name_en']);
            $table->index(['tenant_id', 'parent_id']);
            $table->index(['tenant_id', 'is_active']);
        });

        // ── Tag ─────────────────────────────────────────────────────
        Schema::create('library_tags', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('color', 20)->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'name']);
        });

        // ── Shelf / Location (Section → Row → Shelf → Position) ─────
        Schema::create('library_shelves', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('section_name', 100);
            $table->string('row_name', 100);
            $table->string('shelf_name', 100);
            $table->string('position', 50)->nullable();
            $table->string('location_code', 100)->nullable(); // print-ready combined code
            $table->unsignedInteger('capacity')->nullable();
            $table->string('dewey_from', 20)->nullable(); // Dewey auto shelf suggestion start
            $table->string('dewey_to', 20)->nullable(); // Dewey auto shelf suggestion end
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'section_name', 'row_name', 'shelf_name']);
            $table->index(['tenant_id', 'is_active']);
        });

        // ── Book (Master Title) ──────────────────────────────────────
        Schema::create('library_books', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('import_batch_id')->nullable()->constrained('library_import_batches')->nullOnDelete();
            $table->string('title_bn', 255)->nullable();
            $table->string('title_en', 255)->nullable();
            $table->string('subtitle', 255)->nullable();
            $table->string('publisher_name', 200)->nullable();
            $table->string('publication_place', 150)->nullable();
            $table->smallInteger('publication_year')->nullable();
            $table->string('edition', 50)->nullable(); // 1st / 2nd / Revised
            $table->string('isbn10', 20)->nullable();
            $table->string('isbn13', 20)->nullable();
            $table->string('issn', 20)->nullable();
            $table->string('language', 20)->default('other'); // bn|en|ar|other
            $table->unsignedInteger('total_pages')->nullable();
            $table->string('book_size', 20)->nullable(); // A4|A5|Custom
            $table->string('cover_type', 20)->nullable(); // hard|soft|spiral
            $table->string('cover_image_path', 500)->nullable();
            $table->string('table_of_contents_path', 500)->nullable();
            $table->text('summary')->nullable();
            $table->string('subject', 150)->nullable();
            $table->jsonb('keywords')->nullable(); // string[]
            $table->string('dewey_number', 20)->nullable(); // 000-999 with optional sub-class (e.g. 530.1)
            $table->string('class_level', 100)->nullable();
            $table->string('age_group', 30)->nullable(); // children|young_adult|general
            $table->string('series_name', 150)->nullable();
            $table->string('volume_number', 30)->nullable();
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'isbn13']);
            $table->unique(['tenant_id', 'isbn10']);
            $table->index(['tenant_id', 'dewey_number']);
            $table->index(['tenant_id', 'language']);
            $table->index(['tenant_id', 'age_group']);
            $table->index(['tenant_id', 'import_batch_id']);
            $table->index(['tenant_id', 'created_at']);
        });

        // ── Book Author / Editor / Translator (multiple) ────────────
        Schema::create('library_book_authors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('book_id')->constrained('library_books')->cascadeOnDelete();
            $table->string('name', 200);
            $table->string('name_bn', 200)->nullable();
            $table->string('role', 20)->default('author'); // author|editor|translator
            $table->unsignedInteger('display_order')->default(0);
            $table->timestampsTz();

            $table->index(['tenant_id', 'book_id']);
            $table->index(['tenant_id', 'name']);
        });

        // ── Book ↔ Category ─────────────────────────────────────────
        Schema::create('library_book_categories', function (Blueprint $table) {
            $table->foreignUuid('book_id')->constrained('library_books')->cascadeOnDelete();
            $table->foreignUuid('category_id')->constrained('library_categories')->cascadeOnDelete();
            $table->timestampsTz();

            $table->primary(['book_id', 'category_id']);
            $table->index('category_id');
        });

        // ── Book ↔ Tag ──────────────────────────────────────────────
        Schema::create('library_book_tags', function (Blueprint $table) {
            $table->foreignUuid('book_id')->constrained('library_books')->cascadeOnDelete();
            $table->foreignUuid('tag_id')->constrained('library_tags')->cascadeOnDelete();
            $table->timestampsTz();

            $table->primary(['book_id', 'tag_id']);
            $table->index('tag_id');
        });

        // ── Physical Copy ───────────────────────────────────────────
        Schema::create('library_book_copies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('book_id')->constrained('library_books')->cascadeOnDelete();
            $table->string('accession_number', 60);
            $table->date('accession_date')->nullable();
            $table->unsignedInteger('copy_number')->default(1);
            $table->decimal('purchase_price', 10, 2)->nullable();
            $table->date('purchase_date')->nullable();
            $table->string('vendor_name', 150)->nullable(); // vendor or donor name
            $table->string('source', 25)->default('purchased'); // purchased|donated|government_supply|custom
            $table->string('condition', 20)->default('new'); // new|good|fair|poor|damaged
            $table->string('status', 20)->default('available'); // available|borrowed|reserved|lost|damaged|under_repair|withdrawn
            $table->uuid('current_borrower_id')->nullable(); // member reference wired in Phase 2
            $table->date('expected_return_date')->nullable();
            $table->foreignUuid('shelf_id')->nullable()->constrained('library_shelves')->nullOnDelete();
            $table->foreignUuid('original_shelf_id')->nullable()->constrained('library_shelves')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->string('barcode', 60);
            $table->string('barcode_format', 20)->default('CODE128'); // CODE128|EAN13|CODE39
            $table->string('qr_code', 80)->nullable(); // stable QR token; payload built dynamically
            $table->boolean('is_demo')->default(false);
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'accession_number']);
            $table->unique(['tenant_id', 'barcode']);
            $table->unique('qr_code');
            $table->index(['tenant_id', 'book_id']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'shelf_id']);
            $table->index(['tenant_id', 'current_borrower_id']);
            $table->index(['tenant_id', 'expected_return_date']);
        });

        // ── Copy History (who had it & when / status & location trail) ──
        Schema::create('library_copy_histories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('copy_id')->constrained('library_book_copies')->cascadeOnDelete();
            $table->uuid('borrower_id')->nullable(); // member reference wired in Phase 2
            $table->string('borrower_name', 200)->nullable();
            $table->string('action', 30); // issued|returned|renewed|status_change|location_change|created
            $table->timestampTz('issued_at')->nullable();
            $table->timestampTz('returned_at')->nullable();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->uuid('from_shelf_id')->nullable();
            $table->uuid('to_shelf_id')->nullable();
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'copy_id', 'created_at']);
            $table->index(['tenant_id', 'borrower_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_copy_histories');
        Schema::dropIfExists('library_book_copies');
        Schema::dropIfExists('library_book_tags');
        Schema::dropIfExists('library_book_categories');
        Schema::dropIfExists('library_book_authors');
        Schema::dropIfExists('library_books');
        Schema::dropIfExists('library_shelves');
        Schema::dropIfExists('library_tags');
        Schema::dropIfExists('library_categories');
        Schema::dropIfExists('library_import_batches');
    }
};
