<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Domain\Infrastructure\Schema;
use CodeIgniter\Database\Migration;

class CreateConverterTables extends Migration
{
    public function up(): void
    {
        foreach (Schema::statements() as $sql) {
            $this->db->query($sql);
        }
    }

    public function down(): void
    {
        foreach (Schema::dropStatements() as $sql) {
            $this->db->query($sql);
        }
    }
}
