import { useCallback, useMemo } from 'react';
import { useCurrentUser } from '@/api/account/queries';
import { updateAutoSleepInput, useServerSubscription, useUpdateServerSubscription } from '@/api/billing/subscriptions';
import {
    useServerAlerts,
    useTestServerAlert,
    useUpdateAlertEmails,
    useUpdateServerAlerts,
} from '@/api/server/alerts/queries';
import { useReinstallServer, useRenameServer } from '@/api/server/queries';
import { canReinstallServer, SKIPPED_INSTALL_SCRIPT_MESSAGE } from '@/lib/serverStatus';
import { usePermissions } from '@/plugins/usePermissions';
import { implementViews } from '../registry';
import { attempt } from './attempt';
import { useLoadedServer } from './loadedServer';
import { useFeature } from '@/features';

export type ServerSettingsPageModel = Readonly<Record<never, never>>;

export interface ServerSftpModel {
    /** The viewer may use SFTP; the block renders nothing otherwise. */
    readonly allowed: boolean;
    readonly ip: string;
    readonly port: number;
    /** The SFTP username, which signs in with the viewer's panel password. */
    readonly username: string;
}

export interface ServerDebugModel {
    /** The name of the node running the server. */
    readonly node: string;
    readonly uuid: string;
}

export interface ServerDetailsValues {
    readonly name: string;
    readonly description: string;
}
export interface ServerRenameModel {
    readonly allowed: boolean;
    /** The details as saved, which the form starts from. */
    readonly values: ServerDetailsValues;
    readonly validateName: (name: string) => string | undefined;
    /** Resolves whether the details were saved; a failure has already been reported. */
    readonly save: (values: ServerDetailsValues) => Promise<boolean>;
}

export interface ServerReinstallModel {
    readonly allowed: boolean;
    /** Why the server cannot be reinstalled, or null when it can. */
    readonly unavailable: string | null;
    /** Resolves whether the reinstall started; a failure has already been reported. */
    readonly reinstall: () => Promise<boolean>;
}

export interface ServerAutoSleepModel {
    /** The viewer pays for this shop server and its plan includes auto-sleep; the block renders nothing otherwise. */
    readonly allowed: boolean;
    /** The game tells who is online (Minecraft Java for now); otherwise "not supported for this game yet". */
    readonly supported: boolean;
    readonly enabled: boolean;
    /** Auto-sleep stopped the server and nobody has started it since. */
    readonly sleeping: boolean;
    /** How long the server must be empty before it sleeps. */
    readonly idleMinutes: number;
    /** How much less sleeping time costs at the renewal. */
    readonly discountPercent: number;
    /** What sleeping saved at the last renewal, in tokens. */
    readonly lastSavedTokens: number;
    readonly saving: boolean;
    /** Resolves whether the switch was saved; a failure has already been reported. */
    readonly setEnabled: (enabled: boolean) => Promise<boolean>;
}

export interface ServerAlertsModel {
    /** The viewer owns the server and crash alerts are on; the block renders nothing otherwise. */
    readonly allowed: boolean;
    /** The settings have not loaded yet. */
    readonly loading: boolean;
    /** Alerts are also emailed (the owner's choice for all their servers). */
    readonly email: boolean;
    readonly webhookSet: boolean;
    /** What identifies the saved webhook (its host and the end of its ID, never the token). */
    readonly webhookHint: string | null;
    readonly saving: boolean;
    readonly testing: boolean;
    /** Resolves whether the switch was saved; a failure has already been reported. */
    readonly setEmail: (email: boolean) => Promise<boolean>;
    /** Saves the webhook URL, or removes it with null; resolves whether it was saved. */
    readonly saveWebhook: (url: string | null) => Promise<boolean>;
    /** Posts a test alert to the URL given, or to the saved webhook with null. */
    readonly testWebhook: (url: string | null) => Promise<boolean>;
}

declare module '../registry' {
    interface ViewModels {
        'page.server.settings': ServerSettingsPageModel;
        'server.sftp': ServerSftpModel;
        'server.debug': ServerDebugModel;
        'server.rename': ServerRenameModel;
        'server.reinstall': ServerReinstallModel;
        'server.autoSleep': ServerAutoSleepModel;
        'server.alerts': ServerAlertsModel;
    }
}

const settingsPageModel: ServerSettingsPageModel = Object.freeze({});

function useSftpModel(): ServerSftpModel {
    const { username } = useCurrentUser();
    const { identifier, sftp_details: sftp } = useLoadedServer().attributes;
    const [allowed] = usePermissions('file.sftp');

    return useMemo(
        () => ({ allowed, ip: sftp.ip, port: sftp.port, username: `${username}.${identifier}` }),
        [allowed, sftp, username, identifier]
    );
}

function useDebugModel(): ServerDebugModel {
    const { node, uuid } = useLoadedServer().attributes;

    return useMemo(() => ({ node, uuid }), [node, uuid]);
}

const validateName = (name: string): string | undefined => (name.length >= 1 ? undefined : 'Required');

function useRenameModel(): ServerRenameModel {
    const { identifier, uuid, name, description } = useLoadedServer().attributes;
    const [allowed] = usePermissions('settings.rename');
    const { mutateAsync } = useRenameServer(identifier);
    const save = useCallback(
        (values: ServerDetailsValues) =>
            attempt(() =>
                mutateAsync({
                    path: { server_uuid: uuid },
                    body: { name: values.name, description: values.description },
                })
            ),
        [mutateAsync, uuid]
    );

    return useMemo(
        () => ({ allowed, values: { name, description: description ?? '' }, validateName, save }),
        [allowed, name, description, save]
    );
}

function useReinstallModel(): ServerReinstallModel {
    const { uuid, status, skip_scripts: skipScripts } = useLoadedServer().attributes;
    const [allowed] = usePermissions('settings.reinstall');
    const { mutateAsync } = useReinstallServer();
    const reinstall = useCallback(
        () => attempt(() => mutateAsync({ path: { server_uuid: uuid } })),
        [mutateAsync, uuid]
    );
    const unavailable = canReinstallServer(status, skipScripts) ? null : SKIPPED_INSTALL_SCRIPT_MESSAGE;

    return useMemo(() => ({ allowed, unavailable, reinstall }), [allowed, unavailable, reinstall]);
}

function useAutoSleepModel(): ServerAutoSleepModel {
    const { identifier } = useLoadedServer().attributes;
    const subscription = useServerSubscription(identifier);
    const { mutateAsync, isPending } = useUpdateServerSubscription();
    const setEnabled = useCallback(
        (enabled: boolean) => attempt(() => mutateAsync(updateAutoSleepInput(identifier, enabled))),
        [mutateAsync, identifier]
    );
    // Auto-sleep switched off by an administrator: the block renders nothing (as for a plan without it).
    const featureOn = useFeature('auto-sleep');
    const sleep = subscription?.status === 'active' && featureOn ? subscription.sleep : null;

    return useMemo(
        () => ({
            allowed: sleep?.allowed ?? false,
            supported: sleep?.supported ?? false,
            enabled: sleep?.enabled ?? false,
            sleeping: sleep?.sleeping ?? false,
            idleMinutes: sleep?.idle_minutes ?? 0,
            discountPercent: sleep?.discount_percent ?? 0,
            lastSavedTokens: sleep?.last_saved_tokens ?? 0,
            saving: isPending,
            setEnabled,
        }),
        [sleep, isPending, setEnabled]
    );
}

function useAlertsModel(): ServerAlertsModel {
    const { uuid, server_owner: owner } = useLoadedServer().attributes;
    const allowed = useFeature('crash-alerts') && owner;
    const settings = useServerAlerts(uuid, allowed);
    const update = useUpdateServerAlerts();
    const test = useTestServerAlert();
    const emails = useUpdateAlertEmails();
    const { mutateAsync: updateAsync } = update;
    const { mutateAsync: testAsync } = test;
    const { mutateAsync: emailsAsync } = emails;

    const setEmail = useCallback((email: boolean) => attempt(() => emailsAsync({ body: { email } })), [emailsAsync]);
    const saveWebhook = useCallback(
        (url: string | null) =>
            attempt(() => updateAsync({ path: { server_uuid: uuid }, body: { discord_webhook: url ?? '' } })),
        [updateAsync, uuid]
    );
    const testWebhook = useCallback(
        (url: string | null) =>
            attempt(() =>
                testAsync({ path: { server_uuid: uuid }, body: url === null ? {} : { discord_webhook: url } })
            ),
        [testAsync, uuid]
    );

    return useMemo(
        () => ({
            allowed,
            loading: allowed && settings === null,
            email: settings?.email ?? true,
            webhookSet: settings?.discord_webhook_set ?? false,
            webhookHint: settings?.discord_webhook_hint ?? null,
            saving: update.isPending || emails.isPending,
            testing: test.isPending,
            setEmail,
            saveWebhook,
            testWebhook,
        }),
        [allowed, settings, update.isPending, emails.isPending, test.isPending, setEmail, saveWebhook, testWebhook]
    );
}

const succeeded = async () => true;

const alertsFixture = (options: Partial<ServerAlertsModel> = {}): ServerAlertsModel => ({
    allowed: true,
    loading: false,
    email: true,
    webhookSet: true,
    webhookHint: 'discord.com, webhook ...5678',
    saving: false,
    testing: false,
    setEmail: succeeded,
    saveWebhook: succeeded,
    testWebhook: succeeded,
    ...options,
});

const autoSleepFixture = (options: Partial<ServerAutoSleepModel> = {}): ServerAutoSleepModel => ({
    allowed: true,
    supported: true,
    enabled: true,
    sleeping: false,
    idleMinutes: 15,
    discountPercent: 50,
    lastSavedTokens: 120,
    saving: false,
    setEnabled: succeeded,
    ...options,
});

const sftpFixture = (options: Partial<ServerSftpModel> = {}): ServerSftpModel => ({
    allowed: true,
    ip: '203.0.113.10',
    port: 2022,
    username: 'alex.a1b2c3d4',
    ...options,
});

const renameFixture = (options: Partial<ServerRenameModel> = {}): ServerRenameModel => ({
    allowed: true,
    values: { name: 'Survival', description: 'The main survival world.' },
    validateName,
    save: succeeded,
    ...options,
});

implementViews({
    'page.server.settings': {
        use: () => settingsPageModel,
        fixtures: { default: () => settingsPageModel },
    },
    'server.sftp': {
        use: useSftpModel,
        fixtures: {
            default: () => sftpFixture(),
            ipv6: () => sftpFixture({ ip: '2001:db8::10' }),
            denied: () => sftpFixture({ allowed: false }),
        },
    },
    'server.debug': {
        use: useDebugModel,
        fixtures: { default: () => ({ node: 'Node 1', uuid: '11111111-1111-4111-8111-111111111111' }) },
    },
    'server.rename': {
        use: useRenameModel,
        fixtures: {
            default: () => renameFixture(),
            empty: () => renameFixture({ values: { name: 'Survival', description: '' } }),
            denied: () => renameFixture({ allowed: false }),
        },
    },
    'server.autoSleep': {
        use: useAutoSleepModel,
        fixtures: {
            default: () => autoSleepFixture(),
            off: () => autoSleepFixture({ enabled: false, lastSavedTokens: 0 }),
            sleeping: () => autoSleepFixture({ sleeping: true }),
            unsupported: () => autoSleepFixture({ supported: false, enabled: false }),
            denied: () => autoSleepFixture({ allowed: false }),
        },
    },
    'server.alerts': {
        use: useAlertsModel,
        fixtures: {
            default: () => alertsFixture(),
            noWebhook: () => alertsFixture({ webhookSet: false, webhookHint: null }),
            emailOff: () => alertsFixture({ email: false }),
            loading: () => alertsFixture({ loading: true }),
            denied: () => alertsFixture({ allowed: false }),
        },
    },
    'server.reinstall': {
        use: useReinstallModel,
        fixtures: {
            default: () => ({ allowed: true, unavailable: null, reinstall: succeeded }),
            skipped: () => ({ allowed: true, unavailable: SKIPPED_INSTALL_SCRIPT_MESSAGE, reinstall: succeeded }),
            denied: () => ({ allowed: false, unavailable: null, reinstall: succeeded }),
        },
    },
});
