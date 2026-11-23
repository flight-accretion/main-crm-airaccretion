<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class ChangeStatusToIntegerInVendorsTable extends Migration
{
    public function up()
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE vendors ALTER COLUMN status DROP DEFAULT');
            DB::statement('ALTER TABLE vendors ALTER COLUMN status TYPE INTEGER USING status::integer');
            DB::statement('ALTER TABLE vendors ALTER COLUMN status SET DEFAULT 1');
            return;
        }

        // For MySQL/MariaDB, use MODIFY COLUMN
        DB::statement('ALTER TABLE vendors MODIFY COLUMN status INT DEFAULT 1');
    }

    public function down()
    {
        if (DB::getDriverName() === 'pgsql') {
            if (DB::table('vendors')->whereNotIn('status', [0, 1])->exists()) {
                throw new RuntimeException('Vendor statuses other than 0 or 1 cannot be rolled back to boolean.');
            }
            DB::statement('ALTER TABLE vendors ALTER COLUMN status DROP DEFAULT');
            DB::statement('ALTER TABLE vendors ALTER COLUMN status TYPE BOOLEAN USING status::boolean');
            DB::statement('ALTER TABLE vendors ALTER COLUMN status SET DEFAULT FALSE');
            return;
        }

        // Revert to boolean equivalent
        DB::statement('ALTER TABLE vendors MODIFY COLUMN status BOOLEAN DEFAULT 0');
    }
}
