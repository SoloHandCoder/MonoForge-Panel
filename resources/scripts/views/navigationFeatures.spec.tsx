/** @vitest-environment jsdom */
import { act, cleanup, render, screen } from '@testing-library/react';
import { afterEach, beforeAll, expect, it } from 'vitest';
import type { FeatureKey } from '@/features';
import { publishAreaNav } from '@/router/nav';
import { createExtensionTestHost, createTestServer, type ExtensionTestHost } from '@/sdk/testing';
import { useNavigation } from './navigation';

let host: ExtensionTestHost | undefined;

beforeAll(() => {
    publishAreaNav('server', [
        { segment: '', label: 'Console', exact: true },
        { segment: 'plugins', label: 'Plugins', feature: 'plugins' },
        { segment: 'assistant', label: 'Assistant', permission: 'assistant.use', feature: 'ai-server-assistant' },
    ]);
});

afterEach(() => {
    cleanup();
    host?.dispose();
    host = undefined;
});

function Labels() {
    return (
        <p>
            {useNavigation('server')
                .items.map((item) => item.label)
                .join(',')}
        </p>
    );
}

async function renderWith(features: Partial<Record<FeatureKey, boolean>>, permissions: string[]) {
    host = createExtensionTestHost({
        server: createTestServer({ identifier: 'abc', owner: false, permissions }),
        path: '/server/abc',
        siteSettings: { name: 'Panel', locale: 'en', recaptcha: { enabled: false, siteKey: '' }, features },
    });

    await act(async () => {
        render(<Labels />, { wrapper: host!.Wrapper });
    });
}

it('lists a feature only while it is on, and the assistant only for subusers who may use it', async () => {
    await renderWith({ plugins: true, 'ai-server-assistant': true }, ['assistant.use']);
    expect(screen.getByText('Console,Plugins,Assistant')).toBeInTheDocument();
    cleanup();
    host?.dispose();

    await renderWith({ plugins: false, 'ai-server-assistant': true }, ['assistant.use']);
    expect(screen.getByText('Console,Assistant')).toBeInTheDocument();
    cleanup();
    host?.dispose();

    await renderWith({ plugins: true, 'ai-server-assistant': false }, ['assistant.use']);
    expect(screen.getByText('Console,Plugins')).toBeInTheDocument();
    cleanup();
    host?.dispose();

    await renderWith({ plugins: true, 'ai-server-assistant': true }, ['file.read']);
    expect(screen.getByText('Console,Plugins')).toBeInTheDocument();
});

it('lists every link when the page carries no feature states', async () => {
    await renderWith({}, ['assistant.use']);
    expect(screen.getByText('Console,Plugins,Assistant')).toBeInTheDocument();
});
