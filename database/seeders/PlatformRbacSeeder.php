<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class PlatformRbacSeeder extends Seeder
{
    /**
     * Platform (Back Office) permissions — namespaced `bo.*` and flagged
     * is_platform so they never mix with tenant RBAC on the shared web guard.
     */
    public const PERMISSIONS = [
        'bo.dashboard.view',
        'bo.customers.view',
        // Opening a workspace on someone's behalf. A write, so not folded into
        // the view permission support desks are handed.
        'bo.customers.create',
        // Correcting what a customer registered with — owner e-mail and
        // WhatsApp, billing name and tax document.
        'bo.customers.update',
        // People who signed up and never activated a plan: the follow-up list,
        // and writing to them on WhatsApp in the platform's name.
        'bo.prospects.manage',
        'bo.users.view',
        // Rewriting a customer's e-mail or password is taking the account over,
        // so it is not something the read-only Users page grants.
        'bo.users.manage',
        'bo.connections.view',
        'bo.statistics.view',
        'bo.impersonate',
        'bo.audit.view',
        'bo.logs.view',
        'bo.admins.manage',
        'bo.roles.manage',
        'bo.plans.manage',
        'bo.subscriptions.manage',
        // Invoices and Payments are two lenses on the same table, so one permission.
        'bo.invoices.view',
        'bo.revenue.view',
        'bo.settings.manage',
        'bo.ai-usage.view',
        // The pool of provider API keys the platform rents to workspaces. Its
        // own permission because it is the one screen holding raw provider
        // secrets, and because revoking a key there stops AI for every
        // workspace sharing it.
        'bo.ai-tokens.manage',
        // The prepaid balances those rentals are spent from, including the
        // ability to comp credit or claw a charge back. Deliberately apart from
        // the pool: support fixing a balance should not also be holding the
        // keys the whole platform runs on.
        'bo.credits.manage',
        // The trained-agent catalog: categories, blueprints and their prices.
        // Separate from bo.plans.manage because it is content authoring as much
        // as pricing — the person writing a medical-office prompt is not
        // necessarily the person allowed to reprice the platform's plans.
        'bo.trained-agents.manage',
        // Pausing another company's live campaign is an intervention, not a
        // read, so it is not folded into an existing view permission.
        'bo.broadcasts.manage',
        'bo.health.view',
        'bo.storage.view',
        'bo.conversations.view',
        // The CNPJá quota the prospecting searches spend (dashboard tab).
        'bo.prospecting.view',
        // Virtual numbers rented from API Way, across every workspace. An
        // operations view of one shared upstream account: a single cap and a
        // single monthly bill, so it belongs beside health and storage rather
        // than behind the credentials screen that configures it.
        'bo.numbers.view',
        'bo.reports.export',
        // Every per-use selling price — AI markup and models, virtual numbers,
        // prospecting, campaign e-mail — on one page. Apart
        // from bo.settings.manage: holding a provider's credentials is not the
        // same job as deciding what the platform charges for it.
        'bo.pricing.manage',
        // Granting a feature outside the plan bypasses billing; kept apart from
        // bo.subscriptions.manage so it can be handed out separately.
        'bo.entitlements.manage',
        // The countries the platform sells in and the domains each is reached
        // on. A market's currency is what its workspaces are billed in for
        // good, so this is not folded into bo.settings.manage.
        'bo.markets.manage',
        // Coupons: a percentage off plan charges or a bonus on top-ups. Money
        // given away on every charge it touches, so not part of bo.plans.manage.
        'bo.coupons.manage',
        // Affiliators: who earns a share of the plans they bring in, and the
        // payouts made to them.
        'bo.affiliates.manage',
        // Tutorial videos: the library every workspace's dashboard shows next
        // to the feature each video explains.
        'bo.tutorials.manage',
    ];

    public function run(): void
    {
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $name) {
            Permission::updateOrCreate(
                ['name' => $name, 'guard_name' => 'web'],
                ['is_platform' => true],
            );
        }

        // super-admin is the built-in platform role: full access, undeletable.
        $superAdmin = Role::updateOrCreate(
            ['name' => 'super-admin', 'guard_name' => 'web'],
            ['is_platform' => true],
        );
        $superAdmin->syncPermissions(Permission::where('is_platform', true)->get());

        $this->command->info('Platform RBAC seeded.');
    }
}
