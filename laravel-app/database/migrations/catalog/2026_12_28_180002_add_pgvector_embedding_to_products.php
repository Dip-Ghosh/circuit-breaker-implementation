<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Adds pgvector embedding column (vector(1536)) + HNSW cosine index to catalog_db.products.
     */
    protected $connection = 'catalog';

    public function up(): void
    {
        $conn = DB::connection($this->connection);
        $driver = $conn->getDriverName();

        if ($driver === 'pgsql') {
            $conn->statement('CREATE EXTENSION IF NOT EXISTS vector');
            $conn->statement('ALTER TABLE products ADD COLUMN IF NOT EXISTS embedding vector(1536)');
            $conn->statement(
                'CREATE INDEX IF NOT EXISTS products_embedding_hnsw_cosine
                 ON products USING hnsw (embedding vector_cosine_ops)
                 WITH (m = 16, ef_construction = 64)'
            );
        } else {
            // SQLite fallback for local PHPUnit feature tests (stores JSON float array)
            Schema::connection($this->connection)->table('products', function (Blueprint $table) {
                $table->json('embedding')->nullable();
            });
        }
    }

    public function down(): void
    {
        $conn = DB::connection($this->connection);

        if ($conn->getDriverName() === 'pgsql') {
            $conn->statement('DROP INDEX IF EXISTS products_embedding_hnsw_cosine');
            $conn->statement('ALTER TABLE products DROP COLUMN IF EXISTS embedding');
        } else {
            Schema::connection($this->connection)->table('products', function (Blueprint $table) {
                $table->dropColumn('embedding');
            });
        }
    }
};
