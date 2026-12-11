import type { FeatureKey } from '@/features';

/**
 * The Shop tab's sub-tabs, in order. Each has a route at /panel/shop[/<key>] (see routeTree.ts)
 * that renders ShopContainer, which shows the tab matching the path.
 *
 * "Token packs & Tebex" renders TebexShopTab.tsx (Task P) and "Tunnels" renders tunnels/TunnelsTab.tsx (Task V).
 * A tab with a `feature` notes when that panel feature is switched off (it can still be set up);
 * "Token packs & Tebex" notes it for its packs only, because Tebex payments keep arriving.
 */
export const shopTabs = [
    { key: 'plans', label: 'Plans', path: '/panel/shop', feature: 'shop' },
    { key: 'periods', label: 'Billing periods', path: '/panel/shop/periods', feature: 'shop' },
    { key: 'multipliers', label: 'Price multipliers', path: '/panel/shop/multipliers', feature: 'shop' },
    { key: 'addons', label: 'Add-ons', path: '/panel/shop/addons', feature: 'shop' },
    { key: 'limits', label: 'Limits', path: '/panel/shop/limits', feature: 'shop' },
    { key: 'nodes', label: 'Nodes', path: '/panel/shop/nodes', feature: 'shop' },
    { key: 'trials', label: 'Trials', path: '/panel/shop/trials', feature: 'free-trials' },
    { key: 'token-packs', label: 'Token packs & Tebex', path: '/panel/shop/token-packs', feature: undefined },
    { key: 'tunnels', label: 'Tunnels', path: '/panel/shop/tunnels', feature: 'playit-tunnels' },
    { key: 'coupons', label: 'Coupons', path: '/panel/shop/coupons', feature: 'coupons' },
    { key: 'referrals', label: 'Referrals', path: '/panel/shop/referrals', feature: 'referrals' },
    { key: 'gifts', label: 'Gifts', path: '/panel/shop/gifts', feature: 'token-gifts' },
    { key: 'daily-rewards', label: 'Daily rewards', path: '/panel/shop/daily-rewards', feature: 'daily-rewards' },
] as const satisfies readonly { key: string; label: string; path: string; feature: FeatureKey | undefined }[];

export type ShopTab = (typeof shopTabs)[number]['key'];

/**
 * The sub-tab a /panel/shop path shows among the available ones; anything unknown or switched
 * off shows the first available tab (Plans while the store is on).
 */
export const shopTabFromPath = (
    pathname: string,
    available: (feature: FeatureKey | undefined) => boolean = () => true
): ShopTab => {
    const segment = pathname.replace(/\/+$/, '').split('/panel/shop')[1]?.split('/')[1] ?? '';
    const tabs = shopTabs.filter((tab) => available(tab.feature));

    return (tabs.find((tab) => tab.key === segment) ?? tabs[0] ?? shopTabs[7]).key;
};
