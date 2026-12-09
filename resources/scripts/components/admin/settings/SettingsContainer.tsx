import { useLocation, useNavigate, useSearch } from '@tanstack/react-router';
import { type AdminSettings, useAdminSettings } from '@/api/admin/settings/queries';
import AdminContentBlock from '@/components/admin/AdminContentBlock';
import Spinner from '@/components/elements/Spinner';
import AdvancedSettingsForm from '@/components/admin/settings/AdvancedSettingsForm';
import FeatureSettings from '@/components/admin/settings/FeatureSettings';
import GeneralSettingsForm from '@/components/admin/settings/GeneralSettingsForm';
import HelpSettings from '@/components/admin/settings/HelpSettingsForm';
import LegalSettings from '@/components/admin/settings/LegalSettingsForm';
import LoginProvidersForm from '@/components/admin/settings/LoginProvidersForm';
import MailSettingsForm from '@/components/admin/settings/MailSettingsForm';
import PluginSettingsForm from '@/components/admin/settings/PluginSettingsForm';
import PermissionTemplateSettings from '@/components/admin/settings/PermissionTemplateSettings';
import RegistrationSettings from '@/components/admin/settings/RegistrationSettingsForm';
import StatusPageSettings from '@/components/admin/settings/StatusPageSettingsForm';
import SettingsTabButton from '@/components/admin/settings/SettingsTabButton';
import UpdateSettingsForm from '@/components/admin/settings/UpdateSettingsForm';
import { httpErrorToHuman } from '@/api/http';
import { ServerError } from '@/components/elements/ScreenBlock';
import { Alert } from '@/components/elements/alert';
import type { FeatureKey } from '@/features';
import FeatureOffNotice from '@/components/admin/FeatureOffNotice';

type Tab =
    | 'general'
    | 'mail'
    | 'advanced'
    | 'login-providers'
    | 'registration'
    | 'legal'
    | 'help'
    | 'status'
    | 'plugins'
    | 'templates';
type SettingsSearch = {
    tab?: string;
};

/** A tab with a `feature` notes when that panel feature is switched off (see General > Features). */
const tabs: { key: Tab; label: string; feature?: FeatureKey }[] = [
    { key: 'general', label: 'General' },
    { key: 'mail', label: 'Email' },
    { key: 'advanced', label: 'Advanced' },
    { key: 'login-providers', label: 'Login providers' },
    { key: 'registration', label: 'Registration' },
    { key: 'legal', label: 'Legal' },
    { key: 'help', label: 'Help', feature: 'help-center' },
    { key: 'status', label: 'Status page', feature: 'status-page' },
    { key: 'plugins', label: 'Plugins', feature: 'plugins' },
    { key: 'templates', label: 'Templates', feature: 'permission-templates' },
];

const tabPaths = {
    general: '/panel/settings',
    mail: '/panel/settings/mail',
    advanced: '/panel/settings/advanced',
    'login-providers': '/panel/settings/login-providers',
    registration: '/panel/settings/registration',
    legal: '/panel/settings/legal',
    help: '/panel/settings/help',
    status: '/panel/settings/status',
    plugins: '/panel/settings/plugins',
    templates: '/panel/settings/templates',
} as const satisfies Record<Tab, string>;

const tabFromPath = (pathname: string): Tab | undefined => {
    if (pathname.endsWith('/mail')) {
        return 'mail';
    }

    if (pathname.endsWith('/advanced')) {
        return 'advanced';
    }

    if (pathname.endsWith('/login-providers')) {
        return 'login-providers';
    }

    if (pathname.endsWith('/registration')) {
        return 'registration';
    }

    if (pathname.endsWith('/legal')) {
        return 'legal';
    }

    if (pathname.endsWith('/settings/help')) {
        return 'help';
    }

    if (pathname.endsWith('/status')) {
        return 'status';
    }

    if (pathname.endsWith('/plugins')) {
        return 'plugins';
    }

    if (pathname.endsWith('/templates')) {
        return 'templates';
    }

    return undefined;
};

const parseTab = (tab: string | undefined): Tab =>
    tab === 'mail' ||
    tab === 'advanced' ||
    tab === 'general' ||
    tab === 'login-providers' ||
    tab === 'registration' ||
    tab === 'legal' ||
    tab === 'help' ||
    tab === 'status' ||
    tab === 'plugins' ||
    tab === 'templates'
        ? tab
        : 'general';

function SettingsTabPanel({ tab, settings }: { tab: Tab; settings: AdminSettings }) {
    return (
        <>
            {tab === 'general' && (
                <>
                    <GeneralSettingsForm settings={settings} />
                    <FeatureSettings />
                    <UpdateSettingsForm />
                </>
            )}
            {tab === 'mail' && <MailSettingsForm settings={settings} />}
            {tab === 'advanced' && <AdvancedSettingsForm settings={settings} />}
            {tab === 'login-providers' && <LoginProvidersForm />}
            {tab === 'registration' && <RegistrationSettings />}
            {tab === 'legal' && <LegalSettings />}
            {tab === 'help' && <HelpSettings />}
            {tab === 'status' && <StatusPageSettings />}
            {tab === 'plugins' && <PluginSettingsForm />}
            {tab === 'templates' && <PermissionTemplateSettings />}
        </>
    );
}

export default function SettingsContainer() {
    const navigate = useNavigate();
    const location = useLocation();
    const search = useSearch({ strict: false }) as SettingsSearch;
    const tab = parseTab(tabFromPath(location.pathname) ?? search.tab);
    // A feature that is switched off can still be set up here; its tab says players cannot use it.
    const feature = tabs.find((item) => item.key === tab)?.feature;

    const { data: settings, error, isFetching, refetch } = useAdminSettings();

    if (error && !settings) {
        return <ServerError message={httpErrorToHuman(error)} onRetry={() => refetch()} />;
    }

    return (
        <AdminContentBlock
            title='Admin · Settings'
            heading='Settings'
            description="Manage your panel's general, email, and advanced settings."
        >
            {settings?.meta.load_environment_only && (
                <Alert type='danger' className='mb-6 text-sm'>
                    <span>
                        This Panel reads settings from the environment only. Set <code>APP_ENVIRONMENT_ONLY=false</code>{' '}
                        in your environment file to load settings dynamically. MonoForge's own settings (updates, login
                        providers, sign-up and captcha, hidden IPs, shop and AI) can still be changed here unless their
                        variable is set in the environment; those fields say so.
                    </span>
                </Alert>
            )}
            <div
                className='mb-6 flex overflow-x-auto border-b border-border'
                role='tablist'
                aria-label='Settings sections'
            >
                {tabs.map((item) => (
                    <SettingsTabButton
                        key={item.key}
                        active={tab === item.key}
                        onClick={() =>
                            navigate({
                                to: tabPaths[item.key],
                                replace: true,
                                viewTransition: false,
                            })
                        }
                    >
                        {item.label}
                    </SettingsTabButton>
                ))}
            </div>
            {settings ? (
                <div aria-busy={isFetching}>
                    {feature && <FeatureOffNotice feature={feature} />}
                    <SettingsTabPanel tab={tab} settings={settings} />
                </div>
            ) : (
                <Spinner size='large' centered />
            )}
        </AdminContentBlock>
    );
}
