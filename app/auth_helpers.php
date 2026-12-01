<?php

/**
 * check current user if branch manager
 */

if (!function_exists('isAttendance')) {
    function isAttendance()
    {
        return auth()->check() ? auth()->user()->isAttendance() : false;
    }
}

if (!function_exists('isOwner')) {
    function isOwner()
    {
        return auth()->check() ? auth()->user()->isOwner() : false;
    }
}
if (!function_exists('isSuperAdmin')) {
    function isSuperAdmin()
    {
        return auth()->check() ? auth()->user()->isSuperAdmin() : false;
    }
}
if (!function_exists('isBranchManager')) {
    function isBranchManager()
    {
        if (auth()->check()) {
            return auth()->user()->isBranchManager();
        }
        return false;
    }
}
if (!function_exists('isBranchManagerOnly')) {
    function isBranchManagerOnly(): bool
    {
        if (auth()->check()) {
            return auth()->user()->isBranchManagerOnly();
        }
        return false;
    }
}
if (!function_exists('isSuperVisor')) {
    function isSuperVisor()
    {
        if (auth()->check()) {
            return auth()->user()->isSuperVisor();
        }
        return false;
    }
}
if (!function_exists('isAccountant')) {
    function isAccountant()
    {
        if (auth()->check()) {
            return auth()->user()->isAccountant();
        }
        return false;
    }
}
if (!function_exists('isBranchUser')) {
    function isBranchUser()
    {
        if (auth()->check()) {
            return auth()->user()->isBranchUser();
        }
        return false;
    }
}
if (!function_exists('isChefAssistant')) {
    function isChefAssistant()
    {
        if (auth()->check()) {
            return auth()->user()->isChefAssistant();
        }
        return false;
    }
}
if (!function_exists('isDriver')) {
    function isDriver()
    {
        if (auth()->check()) {
            return auth()->user()->isDriver();
        }
        return false;
    }
}
if (!function_exists('isFinanceManager')) {
    function isFinanceManager()
    {
        if (auth()->check()) {
            return auth()->user()->isFinanceManager();
        }
        return false;
    }
}

if (!function_exists('isHR')) {
    function isHR()
    {
        if (auth()->check()) {
            return auth()->user()->isHR();
        }
        return false;
    }
}

if (!function_exists('isSystemManager')) {
    function isSystemManager()
    {
        return auth()?->user()?->isSystemManager();
    }
}

if (!function_exists('isOpsManager')) {
    function isOpsManager()
    {
        return auth()?->user()?->isOpsManager();
    }
}

if (!function_exists('isStoreManager')) {
    function isStoreManager()
    {
        return auth()->check() ? auth()->user()->isStoreManager() : false;
    }
}

if (!function_exists('isDefaultStoreManager')) {
    function isDefaultStoreManager()
    {
        if (auth()->check()) {
            return auth()->user()->isDefaultStoreManager();
        }
        return false;
    }
}

if (!function_exists('isMaintenanceManager')) {
    function isMaintenanceManager()
    {
        return auth()->check() ? auth()->user()->isMaintenanceManager() : false;
    }
}

if (!function_exists('isStuff')) {
    function isStuff()
    {
        return auth()?->user()?->isStuff();
    }
}

if (!function_exists('isHakimOrAdel')) {
    function isHakimOrAdel(): bool
    {
        if (!auth()->check()) {
            return false;
        }

        return in_array(auth()->user()->email, [
            'hakimahmed123321@gmail.com',
            'adelalqubati12@gmail.com',
        ]);
    }
}
if (!function_exists('isHakimOrAdelOrMaha')) {
    function isHakimOrAdelOrMaha(): bool
    {
        if (!auth()->check()) {
            return false;
        }

        return in_array(auth()->user()->email, [
            'hakimahmed123321@gmail.com',
            'adelalqubati12@gmail.com',
            'yeolbyun2002@gmail.com'
        ]);
    }
}
if (!function_exists('isHakim')) {
    function isHakim(): bool
    {
        if (!auth()->check()) {
            return false;
        }

        return in_array(auth()->user()->email, [
            'hakimahmed123321@gmail.com'
        ]);
    }
}

if (!function_exists('canDeliverOrder')) {
    function canDeliverOrder($order): bool
    {
        return auth()->check() && auth()->user()->canDeliverOrder($order);
    }
}

if (!function_exists('canReadyForDelivery')) {
    function canReadyForDelivery($order): bool
    {
        return auth()->check() && auth()->user()->canReadyForDelivery($order);
    }
}

if (!function_exists('canInTransitOrder')) {
    function canInTransitOrder($order): bool
    {
        return auth()->check() && auth()->user()->canInTransitOrder($order);
    }
}

if (!function_exists('canTransitOrder')) {
    function canTransitOrder($order): bool
    {
        return auth()->check() && auth()->user()->canTransitOrder($order);
    }
}

if (!function_exists('canApproveOrder')) {
    function canApproveOrder($order): bool
    {
        return auth()->check() && auth()->user()->canApproveOrder($order);
    }
}
