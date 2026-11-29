<?php

namespace App\Observers;

use App\Models\User;
use App\Models\Plan;

class UserObserver
{
    /**
     * Handle the User "creating" event.
     */
    public function creating(User $user): void
    {
        // Only assign plans in SaaS mode
        if (isSaas() && $user->type === 'company' && is_null($user->plan_id)) {
            $defaultPlan = Plan::getDefaultPlan();
            if ($defaultPlan) {
                $user->plan_id = $defaultPlan->id;
                $user->plan_is_active = 1;
            }
        }
    }
    
    /**
     * Handle the User "created" event.
     */
    public function created(User $user): void
    {
        // Generate a unique referral code only in SaaS mode
        if (isSaas() && $user->type === 'company' && empty($user->referral_code)) {
            $user->referral_code = 'REF' . str_pad((string) $user->id, 6, '0', STR_PAD_LEFT);
            $user->save();
        }
        
        // Create default settings for new users
        if (isSaas() && $user->type === 'superadmin') {
            createDefaultSettings($user->id);
        } elseif ($user->type === 'company') {            
            copySettingsFromSuperAdmin($user->id);
        }
    }
}