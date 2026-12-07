<?php

use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Services\Authorization\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

/**
 * New permission "balances.excuse". Built-in templates only get their defaults when first created, so give it to
 * the existing Manager template here (Owner gets every permission on sync).
 */
return new class extends Migration
{
    public function up(): void
    {
        $catalog = app(PermissionCatalog::class);
        $catalog->sync();
        $catalog->template(SystemRole::Manager)->givePermissionTo(Permission::BalancesExcuse->value);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Leave the permission in place, like the other grants.
    }
};
