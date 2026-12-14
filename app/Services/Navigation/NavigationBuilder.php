<?php

namespace App\Services\Navigation;

use App\Enums\Portal;
use App\Models\User;
use Illuminate\Support\Facades\Route;

class NavigationBuilder
{
    /**
     * @return list<array{key: string, label: string, items: list<array{key: string, label: string, icon: string, href: ?string, current: bool}>}>
     */
    public function groups(User $user, Portal $portal): array
    {
        $rawGroups = config('navigation.groups', []);
        $grouped = [];

        foreach ($rawGroups as $group) {
            $groupKey = $group['key'] ?? null;
            if (! $groupKey) {
                continue;
            }

            if (! isset($grouped[$groupKey])) {
                $grouped[$groupKey] = [
                    'key' => $groupKey,
                    'label' => __('ui.nav.groups.'.$groupKey),
                    'items' => [],
                    'seenItems' => [],
                ];
            }

            foreach ($group['items'] ?? [] as $item) {
                $itemKey = $item['key'] ?? null;
                if (! $itemKey || isset($grouped[$groupKey]['seenItems'][$itemKey])) {
                    continue;
                }

                $permission = $item['permission'] ?? null;
                if (is_string($permission) && ! $user->hasPermission($permission)) {
                    continue;
                }

                $route = $item['route'] ?? null;
                $name = $route ? $portal->value.'.'.$route : null;
                $href = $name && Route::has($name) ? route($name) : null;

                $grouped[$groupKey]['seenItems'][$itemKey] = true;
                $grouped[$groupKey]['items'][] = [
                    'key' => $itemKey,
                    'label' => __('ui.nav.items.'.$itemKey),
                    'icon' => $item['icon'],
                    'href' => $href,
                    'current' => $this->isCurrent($portal, $item['active'] ?? $route),
                ];
            }
        }

        $groups = [];
        foreach ($grouped as $group) {
            if ($group['items'] !== []) {
                $groups[] = [
                    'key' => $group['key'],
                    'label' => $group['label'],
                    'items' => $group['items'],
                ];
            }
        }

        return $groups;
    }

    /**
     * @return list<array{label: string, href: string}>
     */
    public function quickActions(User $user, Portal $portal): array
    {
        $actions = [];

        foreach (config('navigation.quick_actions') as $action) {
            $portals = $action['portals'] ?? [];

            if (! in_array($portal->value, $portals, true)) {
                continue;
            }

            $permission = $action['permission'] ?? null;

            if (is_string($permission) && ! $user->hasPermission($permission)) {
                continue;
            }

            $name = $portal->value.'.'.$action['route'];

            if (! Route::has($name)) {
                continue;
            }

            $href = route($name);

            $actions[] = [
                'label' => __($action['label']),
                'href' => $href,
                'icon' => $action['icon'] ?? 'plus',
            ];
        }

        return $actions;
    }

    private function isCurrent(Portal $portal, ?string $pattern): bool
    {
        if ($pattern === null) {
            return false;
        }

        return request()->routeIs($portal->value.'.'.$pattern);
    }
}
