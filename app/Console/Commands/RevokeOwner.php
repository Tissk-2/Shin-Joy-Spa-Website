<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\TelegramEnrollment;
use App\Models\TelegramStaffLink;
use App\Models\User;
use App\Support\CustomerIdentity;
use App\Support\Staff\StaffAccessLock;
use App\Support\Staff\StaffAuthority;
use App\Support\Staff\StaffPermissionAudit;
use App\Support\Staff\StaffSchemaException;
use App\Support\Staff\StaffTargetException;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class RevokeOwner extends Command
{
    /** @var string */
    protected $signature = 'owner:revoke {email} {--yes : Skip the confirmation prompt}';

    /** @var string */
    protected $description = 'Revoke owner access without removing the final verified owner';

    public function handle(): int
    {
        $email = CustomerIdentity::email((string) $this->argument('email'));
        $user = User::query()->where('email', $email)->first();

        if (! $user instanceof User) {
            $this->error('A user with that email address was not found.');

            return self::FAILURE;
        }

        $this->line("Target account: {$user->name} <{$user->email}>");

        if (! $this->option('yes') && ! $this->confirm('Revoke owner access from this account?')) {
            $this->warn('No changes were made.');

            return self::SUCCESS;
        }

        try {
            $changed = (new StaffAccessLock(requireSchema: true))->run(function () use ($user, $email): bool {
                $lockedTarget = StaffAuthority::confirmedTarget($user->getKey(), $email, false);

                if (! $lockedTarget->isOwner()) {
                    return false;
                }

                StaffAuthority::protectFinalOwner($lockedTarget);
                StaffPermissionAudit::clearForRoleChange($lockedTarget, 'owner:revoke');
                $this->clearTelegramAccess($lockedTarget);

                $lockedTarget->forceFill(['role' => UserRole::Customer])->save();

                return true;
            });
        } catch (StaffSchemaException|StaffTargetException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if (! $changed) {
            $this->info('This account does not have owner access.');

            return self::SUCCESS;
        }

        $this->info('Owner access revoked.');

        return self::SUCCESS;
    }

    private function clearTelegramAccess(User $lockedTarget): void
    {
        $now = CarbonImmutable::now('UTC')->setMicrosecond(0);
        if (Schema::hasTable('telegram_enrollments')) {
            TelegramEnrollment::query()
                ->where('user_id', $lockedTarget->id)
                ->whereNull('activated_at')
                ->whereNull('cancelled_at')
                ->update(['cancelled_at' => $now]);
        }
        if (Schema::hasTable('telegram_staff_links')) {
            $link = TelegramStaffLink::query()->where('user_id', $lockedTarget->id)->lockForUpdate()->first();
            if ($link !== null) {
                if (Schema::hasTable('telegram_staff_link_changes')) {
                    DB::table('telegram_staff_link_changes')->insert([
                        'target_user_id' => $lockedTarget->id,
                        'target_name' => $lockedTarget->name,
                        'telegram_user_id' => $link->telegram_user_id,
                        'action' => 'revoked',
                        'actor_user_id' => null,
                        'actor_name' => 'owner:revoke',
                        'created_at' => $now,
                    ]);
                }
                $link->delete();
            }
        }
    }
}
