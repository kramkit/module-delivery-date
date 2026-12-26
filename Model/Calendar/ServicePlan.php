<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Calendar;

/** Keep checkout, staff simulations and the final order on one rule path. */
final class ServicePlan
{
    public const FIELDS = ['routes', 'products', 'group_schedules', 'item_schedules'];

    /** @param list<string> $skus */
    public static function resolve(
        Schedule $calendar,
        array $rules,
        string $method,
        string $country,
        string $postcode,
        array $skus,
        int $groupId
    ): Schedule {
        $routing = new Rules($rules['routes'] ?? '', $rules['products'] ?? '');
        $service = new ServiceRules($rules['group_schedules'] ?? '', $rules['item_schedules'] ?? '');
        $routed = $routing->apply($calendar, $method, $country, $postcode, $skus);
        return $service->apply($routed, $groupId, $skus);
    }

    public static function incompatible(Schedule $schedule): bool
    {
        return $schedule->deliveryDays === [0] || $schedule->windowStarts === ['!'];
    }
}
