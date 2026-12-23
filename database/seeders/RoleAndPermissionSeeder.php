<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RoleAndPermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Reset cached roles and permissions
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        // Create permissions
        $permissions = [
            // Contacts
            'contacts.update',
            // Every contact and CRM record of the workspace, not only those of
            // your own connections and the customers you are in charge of.
            'contacts.view-all',

            // CRM: the customer above the channel contacts, and companies.
            // `merge` folds two customers into one and `delete` removes one —
            // both reach every channel contact linked to them, so they are
            // split from editing. `crm-settings.manage` is the workspace's
            // custom fields.
            'customers.view',
            'customers.update',
            'customers.merge',
            'customers.delete',
            'companies.view',
            'companies.manage',
            'crm-settings.manage',
            // CRM sales (phase 2): leads, deals, tasks, logged activity.
            // `pipelines.manage` shapes the boards every deal sits on.
            'leads.view',
            'leads.manage',
            'leads.delete',
            'deals.view',
            'deals.manage',
            'deals.delete',
            'pipelines.manage',
            'crm-tasks.manage',
            'crm-activities.manage',
            // CRM insights (phase 3): shared customer segments, the reports
            // (everyone's sales numbers), and moving data in and out of the
            // workspace in bulk — each the owner's until handed out, except
            // segments, which go with editing customers.
            'segments.manage',
            'crm-reports.view',
            'crm-data.export',
            'crm-data.import',
            // CRM automations (phase 4): rules that act on everyone's records
            // without anybody pressing a button — the owner's until handed out.
            'crm-automations.manage',

            // Conversations. Both sit on top of the assignee / connection-access
            // rules, never instead of them: transfer still needs the thread to
            // be yours, take-over still needs the connection.
            'conversations.transfer',
            'conversations.take-over',
            // Open a resolved conversation again (the contact's latest one).
            'conversations.reopen',
            // Start, pause and resume a flow in one conversation by hand.
            'conversations.manage-flow',
            // Being rung for and answering WhatsApp calls in the dashboard.
            'calls.answer',

            // Connections
            'connections.create',
            'connections.update',
            'connections.connect',
            'connections.oauth',
            'connections.check-status',
            'connections.disconnect',
            'connections.delete',
            'connections.update-automated-messages',

            // API keys for the public API (/v1/*).
            'api-keys.manage',

            // Tags
            'tags.create',
            'tags.update',
            'tags.delete',

            // Agents
            'agents.view',
            'agents.create',
            'agents.update',
            // Held apart from agents.update, which also carries the e-mail and
            // the password: a photo is not a credential.
            'agents.update-avatar',
            // The agent control page: turning a colleague's switch to Offline
            // (never back — the switch stays the agent's to turn on).
            'agents.set-offline',
            'agents.delete',
            // Someone who left: no access, no seat, history kept.
            'agents.deactivate',
            'agents.sync-connections',
            'agents.assign-roles',
            'agents.assign-permissions',

            // Roles
            'roles.view',
            'roles.create',
            'roles.update',
            'roles.delete',

            // Flow
            'flows.view',
            'flows.create',
            'flows.update',
            'flows.delete',

            // MCP — connect an LLM client that then acts as the person who
            // approved it, with that person's own permissions.
            'mcp.connect',

            // AI Agents
            'ai-agents.view',
            'ai-agents.create',
            'ai-agents.update',
            'ai-agents.delete',

            // Statistics
            'statistics.tenant.view',
            'statistics.agents.view',

            // Billing (tenant-side subscription management)
            'billing.view',
            'billing.manage',

            // Service hours (business hours that gate AI → human handoff)
            'service-hours.view',
            'service-hours.update',

            // WhatsApp message templates (Cloud API)
            'templates.view',
            'templates.create',
            'templates.delete',
            'templates.send',

            // Broadcast campaigns. `send` is split from `create` on purpose:
            // drafting a blast and firing it at thousands of customers are
            // different levels of trust.
            'broadcasts.view',
            'broadcasts.create',
            'broadcasts.send',
            'broadcasts.delete',

            // Instagram publishing. `delete` covers our own drafts and
            // schedules only — Instagram Login has no endpoint for removing a
            // post that is already live.
            'instagram-posts.view',
            'instagram-posts.create',
            'instagram-posts.publish',
            'instagram-posts.delete',
            'instagram-comments.manage',

            // YouTube publishing. Unlike Instagram, `delete` reaches a video
            // that is already live — the YouTube API removes it for good.
            // Connecting a channel is its own permission: it hands the
            // workspace a Google grant, which is not the trust posting needs.
            'youtube-accounts.manage',
            'youtube-posts.view',
            'youtube-posts.create',
            'youtube-posts.publish',
            'youtube-posts.delete',
            'youtube-comments.manage',

            // TikTok publishing, on the TikTok inbox connections. `delete`
            // covers our own drafts and schedules only — the Accounts API has
            // no endpoint for removing a live post.
            'tiktok-posts.view',
            'tiktok-posts.create',
            'tiktok-posts.publish',
            'tiktok-posts.delete',
            'tiktok-comments.manage',

            // Virtual numbers rented from API Way. `view` reads the codes that
            // arrive (an OTP is a credential); `manage` spends the prepaid
            // balance and cancels a rental somebody may still be waiting on.
            'numbers.view',
            'numbers.manage',

            // The media library. `view` is browsing it and picking a file to
            // send — something every agent does all day; `manage` uploads,
            // deletes (which breaks the messages already sent with the file)
            // and rents storage against the prepaid balance.
            'gallery.view',
            'gallery.manage',

            // The workspace's shared e-mail templates. Using them needs nothing;
            // `manage` writes the words every agent sends in the business's name.
            'email-templates.manage',

            // Sender domains for e-mail campaigns sent through Amazon SES.
            // Separate from campaigns: it registers the workspace's domain
            // in the platform's SES account and shows the DNS records that
            // prove ownership — a setup step, not a sending one.
            'email-domains.manage',

            // External apps: payment gateways and pixels. `view` lists them and
            // the payments flows took; `manage` pastes the keys that move the
            // workspace's money, which is why editing a flow does not imply it.
            'integrations.view',
            'integrations.manage',

            // The product catalog the AI sells from, and what it sold.
            // `products.manage` edits prices a bot is quoting right now;
            // orders are written by the AI and the gateway, so only read.
            'products.view',
            'products.manage',
            'orders.view',

            // Reservations. `view` reads the calendar, `manage` writes
            // bookings and edits the services a bot is offering right now,
            // `confirm` answers a request from its conversation — every role
            // gets that one (migration 2026_11_03_000200).
            'reservations.view',
            'reservations.manage',
            'reservations.confirm',

            // Incidents: the workspace answering everyone who writes in while
            // something is broken. `view` reads who was told and what they
            // said; `manage` switches one on, which answers customers on every
            // chosen connection.
            'incidents.view',
            'incidents.manage',

            // AI reports: every resolved conversation read once by an AI
            // analyst. `view` reads the reviews of the team and the customer
            // profiles; `manage` switches it on and picks the key it is
            // charged to. Owner only by default.
            'insights.view',
            'insights.manage',

            // Prospecting: searches that spend CNPJá credits. Owner only by
            // default; importing also needs leads.manage + customers.update.
            'prospecting.use',
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(
                ['name' => $permission],
                ['guard_name' => 'web']
            );
        }

        // Create owner role only (other roles will be created dynamically)
        $ownerRole = Role::firstOrCreate(
            ['name' => 'owner'],
            ['guard_name' => 'web']
        );

        // Every workspace permission — not Permission::all(), which also swept
        // in the Back Office's `bo.*` ones when PlatformRbacSeeder had run first
        // and printed them in every workspace's role summary.
        $ownerRole->syncPermissions(Permission::where('is_platform', false)->get());

        // Platform-level Back Office admin role. Access is gated by being an
        // App\Models\Admin holding a platform role (EnsureUserIsSuperAdmin),
        // so it does not need the tenant-scoped permissions above. Flagged
        // here too, so it never shows as a workspace role on an install where
        // PlatformRbacSeeder has not run.
        Role::updateOrCreate(
            ['name' => 'super-admin', 'guard_name' => 'web'],
            ['is_platform' => true]
        );

        $this->command->info('Roles and permissions created successfully!');
    }
}
