import type { QueryClient } from '@tanstack/react-query';
import type { AnyRoute } from '@tanstack/react-router';
import { createRootRouteWithContext, createRoute, lazyRouteComponent, redirect } from '@tanstack/react-router';
import { publishAreaNav, type AreaNavEntry } from '@/router/nav';
import {
    getExtensionScreens,
    prepareExtensions,
    resolveScreenPath,
    type ScreenArea,
    type ScreenParent,
    type SiteExtensionEntry,
} from '@/extensions/registry';
import { extensionScreenComponent } from '@/extensions/screen';
import { accountApiKeysQueryOptions } from '@/api/account/api-keys/queries';
import { accountActivityFacetsQueryOptions, accountActivityLogsQueryOptions } from '@/api/account/activity/queries';
import { friendsQueryOptions } from '@/api/account/friends/queries';
import { permissionTemplatesQueryOptions } from '@/api/account/permission-templates/queries';
import { currentUserQueryOptions } from '@/api/account/queries';
import { accountServersQueryOptions } from '@/api/account/servers/queries';
import { referralsQueryOptions } from '@/api/account/referrals';
import { accountSshKeysQueryOptions } from '@/api/account/ssh-keys/queries';
import { walletQueryOptions } from '@/api/account/wallet/queries';
import { supportTicketQueryOptions, supportTicketsQueryOptions } from '@/api/support/queries';
import { adminSupportTicketQueryOptions } from '@/api/admin/support/queries';
import {
    adminUserListQueryParams,
    adminUserWithServersQueryOptions,
    adminUsersQueryOptions,
    allAdminUsersQueryOptions,
} from '@/api/admin/users/queries';
import { adminMountListQueryParams, adminMountQueryOptions, adminMountsQueryOptions } from '@/api/admin/mounts/queries';
import { adminEggQueryOptions, adminEggsQueryOptions, adminEggVariablesQueryOptions } from '@/api/admin/eggs/queries';
import {
    adminNodeAllocationsQueryOptions,
    adminNodeConfigurationQueryOptions,
    adminNodeListQueryParams,
    adminNodeQueryOptions,
    adminNodeServersQueryOptions,
    adminNodesQueryOptions,
    adminNodeTagsQueryOptions,
    allAdminNodesQueryOptions,
} from '@/api/admin/nodes/queries';
import {
    adminServerDatabasesQueryOptions,
    adminServerListQueryParams,
    adminServerMountsQueryOptions,
    adminServerQueryOptions,
    adminServersQueryOptions,
} from '@/api/admin/servers/queries';
import { adminApiKeyListQueryParams, adminApiKeysQueryOptions } from '@/api/admin/api-keys/queries';
import { adminExtensionsQueryOptions } from '@/api/admin/extensions/queries';
import { adminThemesQueryOptions } from '@/api/admin/themes/queries';
import { adminTagListQueryParams, adminTagsQueryOptions } from '@/api/admin/tags/queries';
import { adminSettingsQueryOptions } from '@/api/admin/settings/queries';
import { adminRegistrationSettingsQueryOptions } from '@/api/admin/settings/registration';
import { adminGuidesQueryOptions, adminHelpArticlesQueryOptions } from '@/api/admin/settings/help';
import { adminLegalDocumentsQueryOptions } from '@/api/admin/settings/legal';
import { adminGamesQueryOptions } from '@/api/admin/games/queries';
import { adminPermissionTemplatesQueryOptions } from '@/api/admin/settings/permissionTemplates';
import { adminStatusPageSettingsQueryOptions } from '@/api/admin/settings/status';
import { adminPluginSettingsQueryOptions } from '@/api/admin/settings/plugins';
import { adminActivityFacetsQueryOptions, adminActivityLogsQueryOptions } from '@/api/admin/activity/queries';
import { adminAnnouncementsQueryOptions } from '@/api/admin/announcements/queries';
import { adminMaintenanceWindowsQueryOptions } from '@/api/admin/maintenance/queries';
import { adminShopCategoriesQueryOptions, adminShopPlansQueryOptions } from '@/api/admin/shop/queries';
import { adminVersionQueryOptions } from '@/api/admin/version/queries';
import { adminRevenueQueryOptions } from '@/api/admin/billing/queries';
import { adminLiveUsageQueryOptions, adminStorageUsageQueryOptions } from '@/api/admin/insights/queries';
import {
    adminLocationListQueryParams,
    adminLocationQueryOptions,
    adminLocationsQueryOptions,
    allAdminLocationsQueryOptions,
} from '@/api/admin/locations/queries';
import {
    adminDatabaseHostDatabasesQueryOptions,
    adminDatabaseHostListQueryParams,
    adminDatabaseHostQueryOptions,
    adminDatabaseHostsQueryOptions,
} from '@/api/admin/database-hosts/queries';
import { selectServerPermissions, serverQueryOptions } from '@/api/server/queries';
import { serverBackupsQueryOptions } from '@/api/server/backups/queries';
import { serverDatabasesQueryOptions } from '@/api/server/databases/queries';
import { serverAllocationsQueryOptions } from '@/api/server/network/queries';
import { serverStartupQueryOptions } from '@/api/server/startup/queries';
import { serverScheduleQueryOptions, serverSchedulesQueryOptions } from '@/api/server/schedules/queries';
import { serverSubusersQueryOptions } from '@/api/server/users/queries';
import { serverActivityFacetsQueryOptions, serverActivityLogsQueryOptions } from '@/api/server/activity/queries';
import { systemPermissionsQueryOptions } from '@/api/system/queries';
import { siteSettingsQueryOptions } from '@/api/settings/queries';
import { storeCatalogQueryOptions } from '@/api/store/queries';
import { publicHelpQueryOptions } from '@/api/help';
import { getBootstrapExtensions, hasBootstrapSession } from '@/bootstrap';
import { requireFeature } from '@/features';
import { registerClassPrefixes } from '@/lib/cn';
import AuthenticatedLayout from '@/router/layouts/AuthenticatedLayout';
import RootLayout from '@/router/layouts/RootLayout';
import RootNotFound from '@/router/RootNotFound';
import { RouteAccessDenied } from '@/router/RouteError';
import { eggIdParam, idParam, scheduleIdParam, ticketIdParam } from '@/router/params';
import { parseRedirectSearch } from '@/router/redirect';
import { componentRoute, layoutRoute, pageRoute, requireServerPermission } from '@/router/viewRoutes';
import { preloadView } from '@/views/View';
import {
    parseActivitySearch,
    parseAssistantSearch,
    parseAdminListSearch,
    parseApiKeyListSearch,
    parseDashboardSearch,
    parseDatabaseHostListSearch,
    parseEditorSearch,
    parseEmailSearch,
    parseLocationListSearch,
    parseMountListSearch,
    parseNodeListSearch,
    parsePageSearch,
    parseServerListSearch,
    parseTagListSearch,
    parseUserListSearch,
} from '@/router/search';

type RouterContext = {
    queryClient: QueryClient;
};

const rootRoute = createRootRouteWithContext<RouterContext>()({
    loader: async ({ context }) => {
        await context.queryClient.ensureQueryData({ ...siteSettingsQueryOptions(), revalidateIfStale: true });
    },
    component: RootLayout,
    notFoundComponent: RootNotFound,
});

const authRoute = createRoute({
    getParentRoute: () => rootRoute,
    path: 'auth',
    component: layoutRoute('layout.auth'),
});

const authChildren = [
    createRoute({
        getParentRoute: () => authRoute,
        path: 'login',
        component: pageRoute('page.auth.login'),
        validateSearch: parseRedirectSearch,
    }),
    createRoute({
        getParentRoute: () => authRoute,
        path: 'login/checkpoint',
        component: pageRoute('page.auth.checkpoint'),
        validateSearch: parseRedirectSearch,
        // The login screen hands over the confirmation token in history state.
        beforeLoad: ({ location, search }) => {
            if (!location.state.token) {
                throw redirect({ to: '/auth/login', search: { redirect: search.redirect }, replace: true });
            }
        },
    }),
    createRoute({
        getParentRoute: () => authRoute,
        path: 'password',
        component: pageRoute('page.auth.password'),
    }),
    createRoute({
        getParentRoute: () => authRoute,
        path: 'password/reset/$token',
        component: pageRoute('page.auth.passwordReset'),
        validateSearch: parseEmailSearch,
    }),
    createRoute({
        getParentRoute: () => authRoute,
        path: 'register',
        component: pageRoute('page.auth.register'),
        // Sign-up only exists while the panel allows it.
        beforeLoad: async ({ context }) => {
            const settings = await context.queryClient.ensureQueryData(siteSettingsQueryOptions());

            if (!settings.registration?.enabled) {
                throw redirect({ to: '/auth/login', replace: true });
            }
        },
    }),
    // A Discord/Google sign-up accepts the Terms of Service and Privacy Policy here before its
    // account is created.
    createRoute({
        getParentRoute: () => authRoute,
        path: 'register/consent',
        component: componentRoute(() => import('@/components/auth/ProviderSignUpConsent')),
    }),
];

// The Terms of Service, Privacy Policy and Refund Policy: public, outside the sign-in layout. The
// server renders each document into its page (or redirects to the external page).
const legalRoute = createRoute({
    getParentRoute: () => rootRoute,
    path: 'legal/$document',
    component: componentRoute(() => import('@/components/legal/LegalPage')),
});

// The public status page: the panel and its nodes (by display name), readable without signing in.
const statusRoute = createRoute({
    getParentRoute: () => rootRoute,
    path: 'status',
    beforeLoad: requireFeature('status-page'),
    component: componentRoute(() => import('@/components/status/StatusPage')),
});

// The public help center and its articles: readable without signing in; the server adds each page's
// title and description for search engines.
const helpRoute = createRoute({
    getParentRoute: () => rootRoute,
    path: 'help',
    beforeLoad: requireFeature('help-center'),
    loader: ({ context }) => {
        void context.queryClient.prefetchQuery(publicHelpQueryOptions());
    },
    component: componentRoute(() => import('@/components/help/HelpCenterPage')),
});

const helpArticleRoute = createRoute({
    getParentRoute: () => rootRoute,
    path: 'help/$slug',
    beforeLoad: requireFeature('help-center'),
    loader: ({ context }) => {
        void context.queryClient.prefetchQuery(publicHelpQueryOptions());
    },
    component: componentRoute(() => import('@/components/help/HelpArticlePage')),
});

// A server's shareable public page: readable without signing in; the server adds its link preview tags.
const serverPageRoute = createRoute({
    getParentRoute: () => rootRoute,
    path: 's/$slug',
    beforeLoad: requireFeature('public-server-pages'),
    component: componentRoute(() => import('@/components/serverPage/PublicServerPage')),
});

// The server discovery page: the listed public server pages, readable without signing in; the
// server adds its title and description for search engines.
const serverDiscoveryRoute = createRoute({
    getParentRoute: () => rootRoute,
    path: 'servers',
    beforeLoad: requireFeature('server-discovery'),
    component: componentRoute(() => import('@/components/serverPage/ServerDiscoveryPage')),
});

const authenticatedRoute = createRoute({
    getParentRoute: () => rootRoute,
    id: 'authenticated',
    beforeLoad: ({ location }) => {
        // A visitor without a session sees the public homepage at "/" (AuthenticatedLayout).
        if (!hasBootstrapSession() && location.pathname !== '/') {
            throw redirect({ to: '/auth/login', search: parseRedirectSearch({ redirect: location.href }) });
        }
    },
    loader: async ({ context }) => {
        if (!hasBootstrapSession()) {
            return;
        }

        await context.queryClient.ensureQueryData({ ...currentUserQueryOptions(), revalidateIfStale: true });
    },
    // Layouts behind the session are lazy so the login screen does not ship the navigation
    // bar, admin sidebar, or server console in the entry chunk.
    component: AuthenticatedLayout,
});

const DashboardPage = pageRoute('page.dashboard');
const preloadDashboard = DashboardPage.preload;

// The router waits for a matched page's code before showing anything, and "/" matches the dashboard for a
// visitor too. They see the public homepage, so they must not wait for (or download) the dashboard.
DashboardPage.preload = async () => {
    if (hasBootstrapSession()) {
        await preloadDashboard();
    }
};

const dashboardRoute = createRoute({
    getParentRoute: () => authenticatedRoute,
    path: '/',
    validateSearch: parseDashboardSearch,
    loaderDeps: ({ search }) => ({ page: search.page ?? 1, type: search.type }),
    loader: async ({ context, deps }) => {
        // The public homepage stands in for the dashboard without a session.
        if (!hasBootstrapSession()) {
            return;
        }

        const user = await context.queryClient.ensureQueryData({
            ...currentUserQueryOptions(),
            revalidateIfStale: true,
        });

        await context.queryClient.ensureQueryData({
            ...accountServersQueryOptions({ page: deps.page, type: user.rootAdmin ? deps.type : undefined }),
            revalidateIfStale: true,
        });
    },
    component: DashboardPage,
});

// The store prefetches its catalog without waiting on it, so the page draws its own loading state.
const storeRoute = createRoute({
    getParentRoute: () => authenticatedRoute,
    path: 'store',
    beforeLoad: requireFeature('shop'),
    loader: ({ context }) => {
        void context.queryClient.prefetchQuery(storeCatalogQueryOptions());
    },
    component: componentRoute(() => import('@/components/store/StoreContainer')),
});
const storeCheckoutRoute = createRoute({
    getParentRoute: () => authenticatedRoute,
    path: 'store/$planId',
    beforeLoad: requireFeature('shop'),
    loader: ({ context }) => {
        void context.queryClient.prefetchQuery(storeCatalogQueryOptions());
    },
    component: componentRoute(() => import('@/components/store/CheckoutContainer')),
});

const accountRoute = createRoute({
    getParentRoute: () => authenticatedRoute,
    path: 'account',
    component: layoutRoute('layout.account'),
});
const accountChildren = [
    createRoute({
        getParentRoute: () => accountRoute,
        path: '/',
        staticData: { nav: { label: 'Account', exact: true, icon: 'user-round' } },
        component: pageRoute('page.account.overview'),
    }),
    createRoute({
        getParentRoute: () => accountRoute,
        path: 'api',
        staticData: { nav: { label: 'API Credentials', icon: 'key-round' } },
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...accountApiKeysQueryOptions(), revalidateIfStale: true });
        },
        component: pageRoute('page.account.api'),
    }),
    createRoute({
        getParentRoute: () => accountRoute,
        path: 'ssh',
        staticData: { nav: { label: 'SSH Keys', icon: 'terminal' } },
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...accountSshKeysQueryOptions(), revalidateIfStale: true });
        },
        component: pageRoute('page.account.ssh'),
    }),
    createRoute({
        getParentRoute: () => accountRoute,
        path: 'activity',
        staticData: { nav: { label: 'Activity', icon: 'history' } },
        validateSearch: parseActivitySearch,
        loaderDeps: ({ search }) => ({ page: search.page ?? 1, event: search.event, user: search.user }),
        loader: async ({ context, deps }) => {
            await Promise.all([
                context.queryClient.ensureQueryData({
                    ...accountActivityLogsQueryOptions({
                        page: deps.page,
                        filters: { event: deps.event, user: deps.user },
                        sorts: { timestamp: -1 },
                    }),
                    revalidateIfStale: true,
                }),
                context.queryClient.ensureQueryData({
                    ...accountActivityFacetsQueryOptions(),
                    revalidateIfStale: true,
                }),
            ]);
        },
        component: pageRoute('page.account.activity'),
    }),
    createRoute({
        getParentRoute: () => accountRoute,
        path: 'friends',
        staticData: { nav: { label: 'Friends', icon: 'users', feature: 'friends' } },
        beforeLoad: requireFeature('friends'),
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...friendsQueryOptions(), revalidateIfStale: true });
        },
        component: componentRoute(() => import('@/components/account/friends/FriendsContainer')),
    }),
    createRoute({
        getParentRoute: () => accountRoute,
        path: 'templates',
        staticData: { nav: { label: 'Permission Templates', icon: 'user-cog', feature: 'permission-templates' } },
        beforeLoad: requireFeature('permission-templates'),
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({
                ...permissionTemplatesQueryOptions(),
                revalidateIfStale: true,
            });
        },
        component: componentRoute(() => import('@/components/account/templates/PermissionTemplatesContainer')),
    }),
    createRoute({
        getParentRoute: () => accountRoute,
        path: 'wallet',
        staticData: { nav: { label: 'Wallet', icon: 'wallet' } },
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...walletQueryOptions(), revalidateIfStale: true });
        },
        component: componentRoute(() => import('@/components/account/wallet/WalletContainer')),
    }),
    // Phase 7 Task C: the user's referral link and rewards.
    createRoute({
        getParentRoute: () => accountRoute,
        path: 'referrals',
        staticData: { nav: { label: 'Referrals', icon: 'gift', feature: 'referrals' } },
        beforeLoad: requireFeature('referrals'),
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...referralsQueryOptions(), revalidateIfStale: true });
        },
        component: componentRoute(() => import('@/components/account/referrals/ReferralsContainer')),
    }),
    // Phase 6 Task K: the player's support tickets.
    createRoute({
        getParentRoute: () => accountRoute,
        path: 'support',
        staticData: { nav: { label: 'Support', icon: 'life-buoy', feature: 'support-tickets' } },
        beforeLoad: requireFeature('support-tickets'),
        loader: ({ context }) => {
            void context.queryClient.prefetchQuery(supportTicketsQueryOptions(1));
        },
        component: componentRoute(() => import('@/components/account/support/SupportContainer')),
    }),
    createRoute({
        getParentRoute: () => accountRoute,
        path: 'support/$ticketId',
        params: ticketIdParam,
        beforeLoad: requireFeature('support-tickets'),
        loader: ({ context, params }) => {
            void context.queryClient.prefetchQuery(supportTicketQueryOptions(params.ticketId));
        },
        component: componentRoute(() => import('@/components/account/support/SupportTicketContainer')),
    }),
];

const serverRoute = createRoute({
    getParentRoute: () => authenticatedRoute,
    path: 'server/$id',
    beforeLoad: async ({ context, params }) => {
        const server = await context.queryClient.ensureQueryData({
            ...serverQueryOptions(params.id),
            revalidateIfStale: true,
        });

        return { serverUuid: server.attributes.uuid, serverPermissions: selectServerPermissions(server) };
    },
    component: lazyRouteComponent(
        async () =>
            (
                await Promise.all([
                    import('@/router/layouts/ServerLayout'),
                    preloadView('layout.server'),
                    preloadView('server.conflict'),
                ])
            )[0]
    ),
});
const FileEditorFrame = lazyRouteComponent(() => import('@/components/server/files/fileEditorSession'));
const serverChildren = [
    // ServerLayout renders the console itself.
    createRoute({
        getParentRoute: () => serverRoute,
        path: '/',
        staticData: { nav: { label: 'Console', exact: true, icon: 'square-terminal' } },
        component: () => null,
    }),
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'files',
        staticData: { nav: { label: 'Files', permission: 'file.*', hash: '/', icon: 'folder' } },
        beforeLoad: requireServerPermission('file.*'),
        component: pageRoute('page.server.files', 'file.*'),
    }),
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'files/$action',
        beforeLoad: requireServerPermission('file.*'),
        component: pageRoute('page.server.files.editor', 'file.*', FileEditorFrame),
    }),
    // Phase 5: the full-screen editor with tabs. Monaco loads with this route only.
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'editor',
        validateSearch: parseEditorSearch,
        beforeLoad: requireServerPermission(['file.read', 'file.read-content']),
        component: componentRoute(() => import('@/components/server/files/ide/EditorPage')),
    }),
    // Phase 6: one-click plugins, mods and Modrinth modpacks. Browsing needs file.read;
    // installing needs plugins.manage, which the page checks itself. Only listed for servers
    // whose egg belongs to Minecraft in Admin > Games.
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'plugins',
        staticData: {
            nav: {
                label: 'Plugins & mods',
                permission: 'file.read',
                icon: 'puzzle',
                game: 'minecraft',
                feature: 'plugins',
            },
        },
        beforeLoad: async (options) => {
            await requireFeature('plugins')(options);
            requireServerPermission('file.read')(options);
        },
        component: componentRoute(() => import('@/components/server/plugins/PluginsPage')),
    }),
    // Admin > Games: switch a Minecraft server between Vanilla, Paper, Fabric, Forge...
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'versions',
        staticData: {
            nav: {
                label: 'Versions',
                permission: 'file.read',
                icon: 'layers',
                game: 'minecraft',
                feature: 'minecraft-versions',
            },
        },
        beforeLoad: async (options) => {
            await requireFeature('minecraft-versions')(options);
            requireServerPermission('file.read')(options);
        },
        component: componentRoute(() => import('@/components/server/minecraft/VersionsPage')),
    }),
    // Admin > Games: who is online, the whitelist, operators and bans of a Minecraft server.
    // Seeing it needs players.read; changing the lists needs players.manage, which the page checks.
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'players',
        staticData: {
            nav: {
                label: 'Players',
                permission: 'players.read',
                icon: 'user-check',
                game: 'minecraft',
                feature: 'minecraft-players',
            },
        },
        beforeLoad: async (options) => {
            await requireFeature('minecraft-players')(options);
            requireServerPermission('players.read')(options);
        },
        component: componentRoute(() => import('@/components/server/minecraft/PlayersPage')),
    }),
    // Download a Minecraft or Terraria world as a .zip, or upload one. The page checks which
    // of world.download and world.upload the user has.
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'worlds',
        staticData: {
            nav: {
                label: 'Worlds',
                permission: ['world.download', 'world.upload'],
                icon: 'globe',
                game: ['minecraft', 'terraria'],
                feature: 'world-transfer',
            },
        },
        beforeLoad: async (options) => {
            await requireFeature('world-transfer')(options);
            requireServerPermission(['world.download', 'world.upload'])(options);
        },
        component: componentRoute(() => import('@/components/server/worlds/WorldsPage')),
    }),
    // Admin > Games: Terraria's world settings, edited through the startup variables.
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'world',
        staticData: { nav: { label: 'World', permission: 'startup.read', icon: 'trees', game: 'terraria' } },
        beforeLoad: requireServerPermission('startup.read'),
        component: componentRoute(() => import('@/components/server/terraria/WorldSettingsPage')),
    }),
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'databases',
        staticData: { nav: { label: 'Databases', permission: 'database.*', icon: 'database' } },
        beforeLoad: requireServerPermission('database.*'),
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({
                ...serverDatabasesQueryOptions(context.serverUuid),
                revalidateIfStale: true,
            });
        },
        component: pageRoute('page.server.databases', 'database.*'),
    }),
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'schedules',
        staticData: { nav: { label: 'Schedules', permission: 'schedule.*', icon: 'calendar-clock' } },
        beforeLoad: requireServerPermission('schedule.*'),
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({
                ...serverSchedulesQueryOptions(context.serverUuid),
                revalidateIfStale: true,
            });
        },
        component: pageRoute('page.server.schedules', 'schedule.*'),
    }),
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'schedules/$scheduleId',
        params: scheduleIdParam,
        beforeLoad: requireServerPermission('schedule.*'),
        loader: async ({ context, params }) => {
            await context.queryClient.ensureQueryData({
                ...serverScheduleQueryOptions(context.serverUuid, params.scheduleId),
                revalidateIfStale: true,
            });
        },
        component: pageRoute('page.server.schedules.detail', 'schedule.*'),
    }),
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'users/new',
        beforeLoad: requireServerPermission('user.create'),
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...systemPermissionsQueryOptions, revalidateIfStale: true });
        },
        component: pageRoute('page.server.users.create', 'user.create'),
    }),
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'users',
        staticData: { nav: { label: 'Users', permission: 'user.*', icon: 'users' } },
        beforeLoad: requireServerPermission('user.*'),
        loader: async ({ context }) => {
            await Promise.all([
                context.queryClient.ensureQueryData({ ...systemPermissionsQueryOptions, revalidateIfStale: true }),
                context.queryClient.ensureQueryData({
                    ...serverSubusersQueryOptions(context.serverUuid),
                    revalidateIfStale: true,
                }),
            ]);
        },
        component: pageRoute('page.server.users', 'user.*'),
    }),
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'backups',
        staticData: { nav: { label: 'Backups', permission: 'backup.*', icon: 'archive' } },
        validateSearch: parsePageSearch,
        beforeLoad: requireServerPermission('backup.*'),
        loaderDeps: ({ search }) => ({ page: search.page ?? 1 }),
        loader: async ({ context, deps }) => {
            await context.queryClient.ensureQueryData({
                ...serverBackupsQueryOptions(context.serverUuid, deps.page),
                revalidateIfStale: true,
            });
        },
        component: pageRoute('page.server.backups', 'backup.*'),
    }),
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'network',
        staticData: { nav: { label: 'Network', permission: 'allocation.*', icon: 'network' } },
        beforeLoad: requireServerPermission('allocation.*'),
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({
                ...serverAllocationsQueryOptions(context.serverUuid),
                revalidateIfStale: true,
            });
        },
        component: pageRoute('page.server.network', 'allocation.*'),
    }),
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'startup',
        staticData: { nav: { label: 'Startup', permission: 'startup.*', icon: 'rocket' } },
        beforeLoad: requireServerPermission('startup.*'),
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({
                ...serverStartupQueryOptions(context.serverUuid),
                revalidateIfStale: true,
            });
        },
        component: pageRoute('page.server.startup', 'startup.*'),
    }),
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'settings',
        staticData: { nav: { label: 'Settings', permission: ['settings.*', 'file.sftp'], icon: 'settings' } },
        beforeLoad: requireServerPermission(['settings.*', 'file.sftp']),
        component: pageRoute('page.server.settings', ['settings.*', 'file.sftp']),
    }),
    // Phase 6: the shareable public page at /s/$slug.
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'share',
        staticData: {
            nav: {
                label: 'Public page',
                permission: 'share.manage',
                icon: 'share-2',
                group: 'access',
                feature: 'public-server-pages',
            },
        },
        beforeLoad: async (options) => {
            await requireFeature('public-server-pages')(options);
            requireServerPermission('share.manage')(options);
        },
        component: componentRoute(() => import('@/components/server/share/ServerShareContainer')),
    }),
    // Phase 4: the AI assistant. Its link also needs the server assistant switched on (see useNavigation).
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'assistant',
        staticData: {
            nav: {
                label: 'Assistant',
                permission: 'assistant.use',
                icon: 'bot',
                group: 'overview',
                feature: 'ai-server-assistant',
            },
        },
        validateSearch: parseAssistantSearch,
        beforeLoad: async (options) => {
            await requireFeature('ai-server-assistant')(options);
            requireServerPermission('assistant.use')(options);
        },
        component: componentRoute(() => import('@/components/server/assistant/ServerAssistantContainer')),
    }),
    createRoute({
        getParentRoute: () => serverRoute,
        path: 'activity',
        staticData: { nav: { label: 'Activity', permission: 'activity.*', icon: 'history' } },
        validateSearch: parseActivitySearch,
        beforeLoad: requireServerPermission('activity.*'),
        loaderDeps: ({ search }) => ({ page: search.page ?? 1, event: search.event, user: search.user }),
        loader: async ({ context, deps }) => {
            await Promise.all([
                context.queryClient.ensureQueryData({
                    ...serverActivityLogsQueryOptions(context.serverUuid, {
                        page: deps.page,
                        filters: { event: deps.event, user: deps.user },
                        sorts: { timestamp: -1 },
                    }),
                    revalidateIfStale: true,
                }),
                context.queryClient.ensureQueryData({
                    ...serverActivityFacetsQueryOptions(context.serverUuid),
                    revalidateIfStale: true,
                }),
            ]);
        },
        component: pageRoute('page.server.activity', 'activity.*'),
    }),
];

const panelRoute = createRoute({
    getParentRoute: () => authenticatedRoute,
    path: 'panel',
    beforeLoad: async ({ context }) => {
        const user = await context.queryClient.ensureQueryData(currentUserQueryOptions());

        if (!user.rootAdmin) {
            throw new RouteAccessDenied('You do not have permission to access the administrative area.');
        }
    },
    component: layoutRoute('layout.admin'),
});

export const nodeDetailRoute = createRoute({
    getParentRoute: () => panelRoute,
    path: 'nodes/$id',
    params: idParam,
    loader: async ({ context, params }) =>
        context.queryClient.ensureQueryData({
            ...adminNodeQueryOptions(params.id),
            revalidateIfStale: true,
        }),
    component: componentRoute(
        () => import('@/components/admin/nodes/NodeDetailContainer'),
        ['panel.nodes.detail.before', 'panel.nodes.detail.after']
    ),
});
const nodeDetailChildren = [
    createRoute({
        getParentRoute: () => nodeDetailRoute,
        path: '/',
        component: componentRoute(
            () => import('@/components/admin/nodes/NodeAboutTab'),
            ['panel.nodes.detail.about.before', 'panel.nodes.detail.about.after']
        ),
    }),
    createRoute({
        getParentRoute: () => nodeDetailRoute,
        path: 'settings',
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({
                ...allAdminLocationsQueryOptions(),
                revalidateIfStale: true,
            });
        },
        component: componentRoute(
            () => import('@/components/admin/nodes/NodeSettingsTab'),
            ['panel.nodes.detail.settings.before', 'panel.nodes.detail.settings.after']
        ),
    }),
    createRoute({
        getParentRoute: () => nodeDetailRoute,
        path: 'configuration',
        loader: async ({ context, params }) => {
            await context.queryClient.ensureQueryData({
                ...adminNodeConfigurationQueryOptions(params.id),
                revalidateIfStale: true,
            });
        },
        component: componentRoute(
            () => import('@/components/admin/nodes/NodeConfigurationTab'),
            ['panel.nodes.detail.configuration.before', 'panel.nodes.detail.configuration.after']
        ),
    }),
    createRoute({
        getParentRoute: () => nodeDetailRoute,
        path: 'allocation',
        validateSearch: parseAdminListSearch,
        loaderDeps: ({ search }) => ({ page: search.page ?? 1 }),
        loader: async ({ context, deps, params }) => {
            await context.queryClient.ensureQueryData({
                ...adminNodeAllocationsQueryOptions(params.id, deps.page),
                revalidateIfStale: true,
            });
        },
        component: componentRoute(
            () => import('@/components/admin/nodes/NodeAllocationTab'),
            ['panel.nodes.detail.allocations.before', 'panel.nodes.detail.allocations.after']
        ),
    }),
    createRoute({
        getParentRoute: () => nodeDetailRoute,
        path: 'tags',
        loader: async ({ context, params }) => {
            await context.queryClient.ensureQueryData({
                ...adminNodeTagsQueryOptions(params.id),
                revalidateIfStale: true,
            });
        },
        component: componentRoute(
            () => import('@/components/admin/nodes/NodeTagsTab'),
            ['panel.nodes.detail.tags.before', 'panel.nodes.detail.tags.after']
        ),
    }),
    createRoute({
        getParentRoute: () => nodeDetailRoute,
        path: 'servers',
        validateSearch: parseAdminListSearch,
        loaderDeps: ({ search }) => ({ page: search.page ?? 1 }),
        loader: async ({ context, deps, params }) => {
            await context.queryClient.ensureQueryData({
                ...adminNodeServersQueryOptions(params.id, deps.page),
                revalidateIfStale: true,
            });
        },
        component: componentRoute(
            () => import('@/components/admin/nodes/NodeServersTab'),
            ['panel.nodes.detail.servers.before', 'panel.nodes.detail.servers.after']
        ),
    }),
];

export const serverDetailRoute = createRoute({
    getParentRoute: () => panelRoute,
    path: 'servers/$id',
    params: idParam,
    loader: async ({ context, params }) =>
        context.queryClient.ensureQueryData({
            ...adminServerQueryOptions(params.id),
            revalidateIfStale: true,
        }),
    component: componentRoute(
        () => import('@/components/admin/servers/ServerDetailContainer'),
        ['panel.servers.detail.before', 'panel.servers.detail.after']
    ),
});
const serverDetailChildren = [
    createRoute({
        getParentRoute: () => serverDetailRoute,
        path: '/',
        component: componentRoute(
            () => import('@/components/admin/servers/ServerAboutTab'),
            ['panel.servers.detail.about.before', 'panel.servers.detail.about.after']
        ),
    }),
    createRoute({
        getParentRoute: () => serverDetailRoute,
        path: 'details',
        component: componentRoute(
            () => import('@/components/admin/servers/ServerDetailsTab'),
            ['panel.servers.detail.details.before', 'panel.servers.detail.details.after']
        ),
    }),
    createRoute({
        getParentRoute: () => serverDetailRoute,
        path: 'build',
        component: componentRoute(
            () => import('@/components/admin/servers/ServerBuildTab'),
            ['panel.servers.detail.build.before', 'panel.servers.detail.build.after']
        ),
    }),
    createRoute({
        getParentRoute: () => serverDetailRoute,
        path: 'startup',
        component: componentRoute(
            () => import('@/components/admin/servers/ServerStartupTab'),
            ['panel.servers.detail.startup.before', 'panel.servers.detail.startup.after']
        ),
    }),
    createRoute({
        getParentRoute: () => serverDetailRoute,
        path: 'database',
        loader: async ({ context, params }) => {
            const server = await context.queryClient.ensureQueryData({
                ...adminServerQueryOptions(params.id),
                revalidateIfStale: true,
            });

            if (server.attributes.container.installed === 1) {
                await context.queryClient.ensureQueryData({
                    ...adminServerDatabasesQueryOptions(params.id),
                    revalidateIfStale: true,
                });
            }
        },
        component: componentRoute(
            () => import('@/components/admin/servers/ServerDatabaseTab'),
            ['panel.servers.detail.databases.before', 'panel.servers.detail.databases.after']
        ),
    }),
    createRoute({
        getParentRoute: () => serverDetailRoute,
        path: 'mounts',
        loader: async ({ context, params }) => {
            const server = await context.queryClient.ensureQueryData({
                ...adminServerQueryOptions(params.id),
                revalidateIfStale: true,
            });

            if (server.attributes.container.installed === 1) {
                await context.queryClient.ensureQueryData({
                    ...adminServerMountsQueryOptions(params.id),
                    revalidateIfStale: true,
                });
            }
        },
        component: componentRoute(
            () => import('@/components/admin/servers/ServerMountsTab'),
            ['panel.servers.detail.mounts.before', 'panel.servers.detail.mounts.after']
        ),
    }),
    createRoute({
        getParentRoute: () => serverDetailRoute,
        path: 'manage',
        component: componentRoute(
            () => import('@/components/admin/servers/ServerManageTab'),
            ['panel.servers.detail.manage.before', 'panel.servers.detail.manage.after']
        ),
    }),
    createRoute({
        getParentRoute: () => serverDetailRoute,
        path: 'delete',
        component: componentRoute(
            () => import('@/components/admin/servers/ServerDeleteTab'),
            ['panel.servers.detail.delete.before', 'panel.servers.detail.delete.after']
        ),
    }),
];

export const eggDetailRoute = createRoute({
    getParentRoute: () => panelRoute,
    path: 'eggs/$eggId',
    params: eggIdParam,
    loader: async ({ context, params }) =>
        context.queryClient.ensureQueryData({ ...adminEggQueryOptions(params.eggId), revalidateIfStale: true }),
    component: componentRoute(
        () => import('@/components/admin/eggs/EggDetailContainer'),
        ['panel.eggs.detail.before', 'panel.eggs.detail.after']
    ),
});
const eggDetailChildren = [
    createRoute({
        getParentRoute: () => eggDetailRoute,
        path: '/',
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...adminEggsQueryOptions(), revalidateIfStale: true });
        },
        component: componentRoute(
            () => import('@/components/admin/eggs/EggConfigurationTab'),
            ['panel.eggs.detail.configuration.before', 'panel.eggs.detail.configuration.after']
        ),
    }),
    createRoute({
        getParentRoute: () => eggDetailRoute,
        path: 'tags',
        component: componentRoute(
            () => import('@/components/admin/eggs/EggTagsTab'),
            ['panel.eggs.detail.tags.before', 'panel.eggs.detail.tags.after']
        ),
    }),
    createRoute({
        getParentRoute: () => eggDetailRoute,
        path: 'variables',
        loader: async ({ context, params }) => {
            await context.queryClient.ensureQueryData({
                ...adminEggVariablesQueryOptions(params.eggId),
                revalidateIfStale: true,
            });
        },
        component: componentRoute(
            () => import('@/components/admin/eggs/EggVariablesTab'),
            ['panel.eggs.detail.variables.before', 'panel.eggs.detail.variables.after']
        ),
    }),
    createRoute({
        getParentRoute: () => eggDetailRoute,
        path: 'script',
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...adminEggsQueryOptions(), revalidateIfStale: true });
        },
        component: componentRoute(
            () => import('@/components/admin/eggs/EggScriptTab'),
            ['panel.eggs.detail.script.before', 'panel.eggs.detail.script.after']
        ),
    }),
];

export const mountDetailRoute = createRoute({
    getParentRoute: () => panelRoute,
    path: 'mounts/$id',
    params: idParam,
    loader: async ({ context, params }) =>
        context.queryClient.ensureQueryData({
            ...adminMountQueryOptions(params.id),
            revalidateIfStale: true,
        }),
    component: componentRoute(
        () => import('@/components/admin/mounts/MountDetailContainer'),
        ['panel.mounts.detail.before', 'panel.mounts.detail.after']
    ),
});

export const userDetailRoute = createRoute({
    getParentRoute: () => panelRoute,
    path: 'users/$id',
    params: idParam,
    loader: async ({ context, params }) =>
        context.queryClient.ensureQueryData({
            ...adminUserWithServersQueryOptions(params.id),
            revalidateIfStale: true,
        }),
    component: componentRoute(
        async () => ({ default: (await import('@/components/admin/users/UserDetailContainer')).UserDetailLayout }),
        ['panel.users.detail.before', 'panel.users.detail.after']
    ),
});

const userDetailChildren = [
    createRoute({
        getParentRoute: () => userDetailRoute,
        path: '/',
        component: componentRoute(() => import('@/components/admin/users/UserDetailContainer')),
    }),
];

export const locationDetailRoute = createRoute({
    getParentRoute: () => panelRoute,
    path: 'locations/$id',
    params: idParam,
    loader: async ({ context, params }) =>
        context.queryClient.ensureQueryData({
            ...adminLocationQueryOptions(params.id),
            revalidateIfStale: true,
        }),
    component: componentRoute(
        () => import('@/components/admin/locations/LocationDetailContainer'),
        ['panel.locations.detail.before', 'panel.locations.detail.after']
    ),
});

export const databaseHostDetailRoute = createRoute({
    getParentRoute: () => panelRoute,
    path: 'databases/$id',
    params: idParam,
    validateSearch: parsePageSearch,
    loaderDeps: ({ search }) => ({ page: search.page ?? 1 }),
    loader: async ({ context, deps, params }) => {
        const [host] = await Promise.all([
            context.queryClient.ensureQueryData({
                ...adminDatabaseHostQueryOptions(params.id),
                revalidateIfStale: true,
            }),
            context.queryClient.ensureQueryData({
                ...adminDatabaseHostDatabasesQueryOptions(params.id, deps.page),
                revalidateIfStale: true,
            }),
            context.queryClient.ensureQueryData({ ...allAdminNodesQueryOptions(), revalidateIfStale: true }),
            context.queryClient.ensureQueryData({
                ...allAdminLocationsQueryOptions(),
                revalidateIfStale: true,
            }),
        ]);

        return host;
    },
    component: componentRoute(
        () => import('@/components/admin/databases/DatabaseHostDetailContainer'),
        ['panel.databaseHosts.detail.before', 'panel.databaseHosts.detail.after']
    ),
});

const panelChildren = [
    createRoute({
        getParentRoute: () => panelRoute,
        path: '/',
        staticData: { nav: { label: 'Overview', exact: true, icon: 'layout-dashboard' } },
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...adminVersionQueryOptions(), revalidateIfStale: true });
        },
        component: componentRoute(() => import('@/components/admin/overview/OverviewContainer')),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'activity',
        staticData: { nav: { label: 'Activity', icon: 'history' } },
        validateSearch: parseActivitySearch,
        loaderDeps: ({ search }) => ({ page: search.page ?? 1, event: search.event, user: search.user }),
        loader: async ({ context, deps }) => {
            await Promise.all([
                context.queryClient.ensureQueryData({
                    ...adminActivityLogsQueryOptions({
                        page: deps.page,
                        filters: { event: deps.event, user: deps.user },
                        sorts: { timestamp: -1 },
                    }),
                    revalidateIfStale: true,
                }),
                context.queryClient.ensureQueryData({ ...adminActivityFacetsQueryOptions(), revalidateIfStale: true }),
            ]);
        },
        component: componentRoute(
            () => import('@/components/admin/activity/ActivityContainer'),
            ['panel.activity.before', 'panel.activity.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'announcements',
        staticData: { nav: { label: 'Announcements', icon: 'megaphone' } },
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...adminAnnouncementsQueryOptions(), revalidateIfStale: true });
        },
        component: componentRoute(() => import('@/components/admin/announcements/AnnouncementsContainer')),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'maintenance',
        staticData: { nav: { label: 'Maintenance', icon: 'wrench' } },
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({
                ...adminMaintenanceWindowsQueryOptions(),
                revalidateIfStale: true,
            });
        },
        component: componentRoute(() => import('@/components/admin/maintenance/MaintenanceContainer')),
    }),
    // Phase 6 Task K: the support queue. The tab paths render SupportAdminContainer, which picks
    // the tab from the path (see components/admin/support/supportTabs.ts).
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'support',
        staticData: { nav: { label: 'Support', icon: 'life-buoy' } },
        component: componentRoute(() => import('@/components/admin/support/SupportAdminContainer')),
    }),
    ...(['canned-replies', 'categories'] as const).map((tab) =>
        createRoute({
            getParentRoute: () => panelRoute,
            path: `support/${tab}`,
            component: componentRoute(() => import('@/components/admin/support/SupportAdminContainer')),
        })
    ),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'support/$ticketId',
        params: ticketIdParam,
        loader: ({ context, params }) => {
            void context.queryClient.prefetchQuery(adminSupportTicketQueryOptions(params.ticketId));
        },
        component: componentRoute(() => import('@/components/admin/support/AdminSupportTicketContainer')),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'settings',
        staticData: { nav: { label: 'Settings', icon: 'settings' } },
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...adminSettingsQueryOptions(), revalidateIfStale: true });
        },
        component: componentRoute(
            () => import('@/components/admin/settings/SettingsContainer'),
            ['panel.settings.before', 'panel.settings.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'settings/mail',
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...adminSettingsQueryOptions(), revalidateIfStale: true });
        },
        component: componentRoute(
            () => import('@/components/admin/settings/SettingsContainer'),
            ['panel.settings.before', 'panel.settings.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'settings/advanced',
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...adminSettingsQueryOptions(), revalidateIfStale: true });
        },
        component: componentRoute(
            () => import('@/components/admin/settings/SettingsContainer'),
            ['panel.settings.before', 'panel.settings.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'settings/plugins',
        loader: async ({ context }) => {
            await Promise.all([
                context.queryClient.ensureQueryData({ ...adminSettingsQueryOptions(), revalidateIfStale: true }),
                context.queryClient.ensureQueryData({ ...adminPluginSettingsQueryOptions(), revalidateIfStale: true }),
            ]);
        },
        component: componentRoute(
            () => import('@/components/admin/settings/SettingsContainer'),
            ['panel.settings.before', 'panel.settings.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'settings/login-providers',
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...adminSettingsQueryOptions(), revalidateIfStale: true });
        },
        component: componentRoute(
            () => import('@/components/admin/settings/SettingsContainer'),
            ['panel.settings.before', 'panel.settings.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'settings/registration',
        loader: async ({ context }) => {
            await Promise.all([
                context.queryClient.ensureQueryData({ ...adminSettingsQueryOptions(), revalidateIfStale: true }),
                context.queryClient.ensureQueryData({
                    ...adminRegistrationSettingsQueryOptions(),
                    revalidateIfStale: true,
                }),
            ]);
        },
        component: componentRoute(
            () => import('@/components/admin/settings/SettingsContainer'),
            ['panel.settings.before', 'panel.settings.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'settings/legal',
        loader: async ({ context }) => {
            await Promise.all([
                context.queryClient.ensureQueryData({ ...adminSettingsQueryOptions(), revalidateIfStale: true }),
                context.queryClient.ensureQueryData({ ...adminLegalDocumentsQueryOptions(), revalidateIfStale: true }),
            ]);
        },
        component: componentRoute(
            () => import('@/components/admin/settings/SettingsContainer'),
            ['panel.settings.before', 'panel.settings.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'settings/help',
        loader: async ({ context }) => {
            await Promise.all([
                context.queryClient.ensureQueryData({ ...adminSettingsQueryOptions(), revalidateIfStale: true }),
                context.queryClient.ensureQueryData({ ...adminHelpArticlesQueryOptions(), revalidateIfStale: true }),
            ]);
        },
        component: componentRoute(
            () => import('@/components/admin/settings/SettingsContainer'),
            ['panel.settings.before', 'panel.settings.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'settings/status',
        loader: async ({ context }) => {
            await Promise.all([
                context.queryClient.ensureQueryData({ ...adminSettingsQueryOptions(), revalidateIfStale: true }),
                context.queryClient.ensureQueryData({
                    ...adminStatusPageSettingsQueryOptions(),
                    revalidateIfStale: true,
                }),
            ]);
        },
        component: componentRoute(
            () => import('@/components/admin/settings/SettingsContainer'),
            ['panel.settings.before', 'panel.settings.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'settings/templates',
        loader: async ({ context }) => {
            await Promise.all([
                context.queryClient.ensureQueryData({ ...adminSettingsQueryOptions(), revalidateIfStale: true }),
                context.queryClient.ensureQueryData({
                    ...adminPermissionTemplatesQueryOptions(),
                    revalidateIfStale: true,
                }),
            ]);
        },
        component: componentRoute(
            () => import('@/components/admin/settings/SettingsContainer'),
            ['panel.settings.before', 'panel.settings.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'users',
        staticData: { nav: { label: 'Users', icon: 'users' } },
        validateSearch: parseUserListSearch,
        loaderDeps: ({ search }) => ({ page: search.page ?? 1, filter: search.filter ?? '', sort: search.sort }),
        loader: async ({ context, deps }) => {
            await context.queryClient.ensureQueryData({
                ...adminUsersQueryOptions(adminUserListQueryParams(deps.page, deps.filter, deps.sort)),
                revalidateIfStale: true,
            });
        },
        component: componentRoute(
            () => import('@/components/admin/users/UsersContainer'),
            ['panel.users.before', 'panel.users.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'users/new',
        component: componentRoute(
            () => import('@/components/admin/users/CreateUserForm'),
            ['panel.users.create.before', 'panel.users.create.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'locations',
        staticData: { nav: { label: 'Locations', icon: 'map-pin' } },
        validateSearch: parseLocationListSearch,
        loaderDeps: ({ search }) => ({ page: search.page ?? 1, filter: search.filter ?? '', sort: search.sort }),
        loader: async ({ context, deps }) => {
            await context.queryClient.ensureQueryData({
                ...adminLocationsQueryOptions(adminLocationListQueryParams(deps.page, deps.filter, deps.sort)),
                revalidateIfStale: true,
            });
        },
        component: componentRoute(
            () => import('@/components/admin/locations/LocationsContainer'),
            ['panel.locations.before', 'panel.locations.after']
        ),
    }),
    locationDetailRoute,
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'nodes',
        staticData: { nav: { label: 'Nodes', icon: 'network' } },
        validateSearch: parseNodeListSearch,
        loaderDeps: ({ search }) => ({ page: search.page ?? 1, filter: search.filter ?? '', sort: search.sort }),
        loader: async ({ context, deps }) => {
            await context.queryClient.ensureQueryData({
                ...adminNodesQueryOptions(adminNodeListQueryParams(deps.page, deps.filter, deps.sort)),
                revalidateIfStale: true,
            });
        },
        component: componentRoute(
            () => import('@/components/admin/nodes/NodesContainer'),
            ['panel.nodes.before', 'panel.nodes.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'usage',
        staticData: { nav: { label: 'Live usage', icon: 'activity' } },
        // Prefetch without waiting: Wings can take seconds to answer, and the page shows its own spinner.
        loader: ({ context }) => {
            void context.queryClient.prefetchQuery(adminLiveUsageQueryOptions());
        },
        component: componentRoute(() => import('@/components/admin/insights/LiveUsageContainer')),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'storage',
        staticData: { nav: { label: 'Storage', icon: 'hard-drive' } },
        // Prefetch without waiting: Wings can take seconds to answer, and the page shows its own spinner.
        loader: ({ context }) => {
            void context.queryClient.prefetchQuery(adminStorageUsageQueryOptions());
        },
        component: componentRoute(() => import('@/components/admin/insights/StorageContainer')),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'nodes/new',
        component: componentRoute(
            () => import('@/components/admin/nodes/CreateNodeForm'),
            ['panel.nodes.create.before', 'panel.nodes.create.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'servers',
        staticData: { nav: { label: 'Servers', icon: 'server' } },
        validateSearch: parseServerListSearch,
        loaderDeps: ({ search }) => ({ page: search.page ?? 1, filter: search.filter ?? '', sort: search.sort }),
        loader: async ({ context, deps }) => {
            await context.queryClient.ensureQueryData({
                ...adminServersQueryOptions(adminServerListQueryParams(deps.page, deps.filter, deps.sort)),
                revalidateIfStale: true,
            });
        },
        component: componentRoute(
            () => import('@/components/admin/servers/ServersContainer'),
            ['panel.servers.before', 'panel.servers.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'servers/new',
        loader: async ({ context }) => {
            await Promise.all([
                context.queryClient.ensureQueryData({
                    ...allAdminUsersQueryOptions(),
                    revalidateIfStale: true,
                }),
                context.queryClient.ensureQueryData({
                    ...allAdminNodesQueryOptions(),
                    revalidateIfStale: true,
                }),
                context.queryClient.ensureQueryData({
                    ...allAdminLocationsQueryOptions(),
                    revalidateIfStale: true,
                }),
                context.queryClient.ensureQueryData({ ...adminEggsQueryOptions(), revalidateIfStale: true }),
            ]);
        },
        component: componentRoute(
            () => import('@/components/admin/servers/CreateServerForm'),
            ['panel.servers.create.before', 'panel.servers.create.after']
        ),
    }),
    // Phase 3 Task R: the Shop tab. Every sub-tab path renders ShopContainer, which picks the tab from the
    // path (see components/admin/shop/shopTabs.ts), including token-packs (Task P) and tunnels (Task V).
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'shop',
        staticData: { nav: { label: 'Shop', icon: 'store' } },
        loader: async ({ context }) => {
            await Promise.all([
                context.queryClient.ensureQueryData({ ...adminShopCategoriesQueryOptions(), revalidateIfStale: true }),
                context.queryClient.ensureQueryData({ ...adminShopPlansQueryOptions(), revalidateIfStale: true }),
            ]);
        },
        component: componentRoute(() => import('@/components/admin/shop/ShopContainer')),
    }),
    ...(
        [
            'periods',
            'multipliers',
            'addons',
            'limits',
            'nodes',
            'trials',
            'token-packs',
            'tunnels',
            'coupons',
            'referrals',
            'gifts',
            'daily-rewards',
        ] as const
    ).map((tab) =>
        createRoute({
            getParentRoute: () => panelRoute,
            path: `shop/${tab}`,
            component: componentRoute(() => import('@/components/admin/shop/ShopContainer')),
        })
    ),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'shop/plans/new',
        validateSearch: (search: { category?: string | number | boolean | null }): { category?: number } => {
            const category = Number(search.category);

            return Number.isInteger(category) && category > 0 ? { category } : {};
        },
        component: componentRoute(() => import('@/components/admin/shop/plans/PlanEditor')),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'shop/plans/$id',
        params: idParam,
        component: componentRoute(() => import('@/components/admin/shop/plans/PlanEditor')),
    }),
    // Phase 7 Task R: the revenue dashboard, filed under Billing beside the shop.
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'revenue',
        staticData: { nav: { label: 'Revenue', icon: 'chart-column', group: 'billing' } },
        // Prefetch without waiting: the page shows its own spinner.
        loader: ({ context }) => {
            void context.queryClient.prefetchQuery(adminRevenueQueryOptions());
        },
        component: componentRoute(() => import('@/components/admin/billing/RevenueContainer')),
    }),
    // Phase 4: the AI assistant. Every sub-tab path renders AssistantAdminContainer, which picks the tab
    // from the path (see components/admin/assistant/assistantTabs.ts).
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'assistant',
        staticData: { nav: { label: 'AI Assistant', icon: 'bot', group: 'system' } },
        component: componentRoute(() => import('@/components/admin/assistant/AssistantAdminContainer')),
    }),
    ...(['providers', 'settings', 'usage'] as const).map((tab) =>
        createRoute({
            getParentRoute: () => panelRoute,
            path: `assistant/${tab}`,
            component: componentRoute(() => import('@/components/admin/assistant/AssistantAdminContainer')),
        })
    ),
    // The guides for running the panel (root administrators); edited in Settings > Help.
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'help',
        staticData: { nav: { label: 'Help', icon: 'circle-help', group: 'system' } },
        loader: ({ context }) => {
            void context.queryClient.prefetchQuery(adminGuidesQueryOptions());
        },
        component: componentRoute(() => import('@/components/admin/help/AdminHelpContainer')),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'databases',
        staticData: { nav: { label: 'Database Hosts', icon: 'database' } },
        validateSearch: parseDatabaseHostListSearch,
        loaderDeps: ({ search }) => ({ page: search.page ?? 1, filter: search.filter ?? '', sort: search.sort }),
        loader: async ({ context, deps }) => {
            await context.queryClient.ensureQueryData({
                ...adminDatabaseHostsQueryOptions(adminDatabaseHostListQueryParams(deps.page, deps.filter, deps.sort)),
                revalidateIfStale: true,
            });
        },
        component: componentRoute(
            () => import('@/components/admin/databases/DatabaseHostsContainer'),
            ['panel.databaseHosts.before', 'panel.databaseHosts.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'databases/new',
        component: componentRoute(
            () => import('@/components/admin/databases/CreateDatabaseHostForm'),
            ['panel.databaseHosts.create.before', 'panel.databaseHosts.create.after']
        ),
    }),
    databaseHostDetailRoute,
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'mounts',
        staticData: { nav: { label: 'Mounts', icon: 'folder-tree' } },
        validateSearch: parseMountListSearch,
        loaderDeps: ({ search }) => ({ page: search.page ?? 1, filter: search.filter ?? '', sort: search.sort }),
        loader: async ({ context, deps }) => {
            await context.queryClient.ensureQueryData({
                ...adminMountsQueryOptions(adminMountListQueryParams(deps.page, deps.filter, deps.sort)),
                revalidateIfStale: true,
            });
        },
        component: componentRoute(
            () => import('@/components/admin/mounts/MountsContainer'),
            ['panel.mounts.before', 'panel.mounts.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'mounts/new',
        component: componentRoute(
            () => import('@/components/admin/mounts/CreateMountForm'),
            ['panel.mounts.create.before', 'panel.mounts.create.after']
        ),
    }),
    mountDetailRoute,
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'eggs',
        staticData: { nav: { label: 'Eggs', icon: 'egg' } },
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...adminEggsQueryOptions(), revalidateIfStale: true });
        },
        component: componentRoute(
            () => import('@/components/admin/eggs/EggsContainer'),
            ['panel.eggs.before', 'panel.eggs.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'eggs/new',
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...adminEggsQueryOptions(), revalidateIfStale: true });
        },
        component: componentRoute(
            () => import('@/components/admin/eggs/CreateEggForm'),
            ['panel.eggs.create.before', 'panel.eggs.create.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'eggs/catalog',
        component: componentRoute(() => import('@/components/admin/eggs/EggCatalogContainer')),
    }),
    // Which eggs run which game: decides game pages and automatic playit tunnels.
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'games',
        staticData: { nav: { label: 'Games', icon: 'gamepad-2' } },
        loader: ({ context }) => {
            void context.queryClient.prefetchQuery(adminGamesQueryOptions());
        },
        component: componentRoute(() => import('@/components/admin/games/GamesContainer')),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'tags',
        staticData: { nav: { label: 'Tags', icon: 'tag' } },
        validateSearch: parseTagListSearch,
        loaderDeps: ({ search }) => ({ page: search.page ?? 1, filter: search.filter ?? '', sort: search.sort }),
        loader: async ({ context, deps }) => {
            await context.queryClient.ensureQueryData({
                ...adminTagsQueryOptions(adminTagListQueryParams(deps.page, deps.filter, deps.sort)),
                revalidateIfStale: true,
            });
        },
        component: componentRoute(
            () => import('@/components/admin/tags/TagsContainer'),
            ['panel.tags.before', 'panel.tags.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'extensions',
        staticData: { nav: { label: 'Extensions', icon: 'blocks' } },
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...adminExtensionsQueryOptions(), revalidateIfStale: true });
        },
        component: componentRoute(
            () => import('@/components/admin/extensions/ExtensionsContainer'),
            ['panel.extensions.before', 'panel.extensions.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'themes',
        staticData: { nav: { label: 'Themes', icon: 'palette' } },
        loader: async ({ context }) => {
            await context.queryClient.ensureQueryData({ ...adminThemesQueryOptions(), revalidateIfStale: true });
        },
        component: componentRoute(
            () => import('@/components/admin/themes/ThemesContainer'),
            ['panel.themes.before', 'panel.themes.after']
        ),
    }),
    createRoute({
        getParentRoute: () => panelRoute,
        path: 'api',
        staticData: { nav: { label: 'API Keys', icon: 'key-round' } },
        validateSearch: parseApiKeyListSearch,
        loaderDeps: ({ search }) => ({ page: search.page ?? 1, filter: search.filter ?? '', sort: search.sort }),
        loader: async ({ context, deps }) => {
            await context.queryClient.ensureQueryData({
                ...adminApiKeysQueryOptions(adminApiKeyListQueryParams(deps.page, deps.filter, deps.sort)),
                revalidateIfStale: true,
            });
        },
        component: componentRoute(
            () => import('@/components/admin/api/ApiKeysContainer'),
            ['panel.apiKeys.before', 'panel.apiKeys.after']
        ),
    }),
];

const panelResourceRoutes = [nodeDetailRoute, serverDetailRoute, eggDetailRoute, userDetailRoute];

const declaredPath = (route: AnyRoute): string => ('path' in route.options ? route.options.path : undefined) ?? '';

const extensionRoutes = (parent: AnyRoute, area: ScreenArea, resourceParent?: ScreenParent): AnyRoute[] =>
    getExtensionScreens(area, resourceParent).map((screen) =>
        createRoute({
            getParentRoute: () => parent,
            path: screen.path,
            staticData: screen.nav ? { nav: { ...screen.nav, permission: screen.permission, screen } } : {},
            component: extensionScreenComponent(screen, area),
        })
    );

function withExtensionRoutes<TRoutes extends readonly AnyRoute[]>(
    routes: TRoutes,
    parent: AnyRoute,
    area: ScreenArea,
    resourceParent?: ScreenParent
): TRoutes;
function withExtensionRoutes(
    routes: readonly AnyRoute[],
    parent: AnyRoute,
    area: ScreenArea,
    resourceParent?: ScreenParent
): readonly AnyRoute[] {
    return [...routes, ...extensionRoutes(parent, area, resourceParent)];
}

const navEntries = (routes: readonly AnyRoute[]): AreaNavEntry[] =>
    routes.flatMap((route) => {
        const nav = route.options.staticData?.nav;
        const path = declaredPath(route);

        return nav ? [{ ...nav, segment: path === '/' ? '' : resolveScreenPath(path, nav.params) }] : [];
    });

/** Also publishes the area navigation. */
export function buildRouteTree(extensions: readonly SiteExtensionEntry[] = getBootstrapExtensions()) {
    registerClassPrefixes(extensions.map((entry) => entry.prefix));
    prepareExtensions(
        extensions,
        {
            account: accountChildren.map(declaredPath),
            server: serverChildren.map(declaredPath),
            admin: [...panelChildren, ...panelResourceRoutes].map(declaredPath),
        },
        {
            'admin.node': nodeDetailChildren.map(declaredPath),
            'admin.server': serverDetailChildren.map(declaredPath),
            'admin.egg': eggDetailChildren.map(declaredPath),
            'admin.user': userDetailChildren.map(declaredPath),
        }
    );

    const accountRouteChildren = withExtensionRoutes(accountChildren, accountRoute, 'account');
    const serverRouteChildren = withExtensionRoutes(serverChildren, serverRoute, 'server');
    const panelRouteChildren = withExtensionRoutes(
        [
            ...panelChildren,
            nodeDetailRoute.addChildren(
                withExtensionRoutes(nodeDetailChildren, nodeDetailRoute, 'admin', 'admin.node')
            ),
            serverDetailRoute.addChildren(
                withExtensionRoutes(serverDetailChildren, serverDetailRoute, 'admin', 'admin.server')
            ),
            eggDetailRoute.addChildren(withExtensionRoutes(eggDetailChildren, eggDetailRoute, 'admin', 'admin.egg')),
            userDetailRoute.addChildren(
                withExtensionRoutes(userDetailChildren, userDetailRoute, 'admin', 'admin.user')
            ),
        ],
        panelRoute,
        'admin'
    );

    publishAreaNav('account', navEntries(accountRouteChildren));
    publishAreaNav('server', navEntries(serverRouteChildren));
    publishAreaNav('admin', navEntries(panelRouteChildren));

    return rootRoute.addChildren([
        authRoute.addChildren(authChildren),
        legalRoute,
        statusRoute,
        helpRoute,
        helpArticleRoute,
        serverPageRoute,
        serverDiscoveryRoute,
        authenticatedRoute.addChildren([
            dashboardRoute,
            storeRoute,
            storeCheckoutRoute,
            accountRoute.addChildren(accountRouteChildren),
            serverRoute.addChildren(serverRouteChildren),
            panelRoute.addChildren(panelRouteChildren),
        ]),
    ]);
}
