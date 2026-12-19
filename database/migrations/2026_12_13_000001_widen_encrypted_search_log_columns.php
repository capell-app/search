<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = $this->searchLogsTable();

        if (! Schema::hasTable($tableName)) {
            return;
        }

        // The query and the clicked URL are stored encrypted, and the ciphertext of a query near the
        // 255-character limit is several times longer than the query, so a 255-character column cannot hold it.
        Schema::table($tableName, static function (Blueprint $table): void {
            $table->text('query')->change();
            $table->text('clicked_result_url')->nullable()->change();
        });
    }

    /**
     * @migration-forward-only Narrowing the columns again would truncate stored ciphertext.
     */
    public function down(): void {}

    private function searchLogsTable(): string
    {
        return TableName::resolve(Config::string('capell-search.logs.table_name', 'search_logs'));
    }
};
