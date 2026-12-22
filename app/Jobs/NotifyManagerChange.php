<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Notifier;
use App\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class NotifyManagerChange implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  array<int>  $userIds
     */
    public function __construct(
        private array $userIds,
        private string $managerColumn,
        private int $newManagerId
    ) {
    }

    public function handle(): void
    {
        $isAccount = $this->managerColumn === 'account_manager';
        $templateType = $isAccount ? 'account_manager_email' : 'sales_manager_email';
        $categoryName = $isAccount ? 'account-manager-mail' : 'sales-manager-mail';

        $newManager = User::select('first_name', 'last_name', 'email', 'mobile_code', 'mobile', 'skype', 'microsoft_teams_id')
            ->find($this->newManagerId);
        if (! $newManager) {
            return;
        }

        $manager = [
            'manager_first_name' => e((string) $newManager->first_name),
            'manager_last_name' => e((string) $newManager->last_name),
            'manager_email' => e((string) $newManager->email),
            'manager_code' => '+'.$newManager->mobile_code,
            'manager_mobile' => $newManager->mobile,
            'manager_skype' => $newManager->skype,
            'manager_teams' => e((string) $newManager->microsoft_teams_id),
        ];

        User::whereIn('id', $this->userIds)
            ->cursor()
            ->each(fn (User $user) => Notifier::send($templateType, $user, $manager, ['category' => $categoryName]));
    }
}
