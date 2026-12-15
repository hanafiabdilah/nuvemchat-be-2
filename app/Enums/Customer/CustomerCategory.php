<?php

namespace App\Enums\Customer;

/**
 * How the platform counts a workspace (tenants.category), set in the Back
 * Office.
 *
 * Courtesy = the platform gives them the product. They use it like anyone
 * else, but they are left out of the Back Office's numbers — see
 * App\Support\CountedCustomers, the one place that reads this to count.
 */
enum CustomerCategory: string
{
    case Normal = 'normal';
    case Courtesy = 'courtesy';
}
