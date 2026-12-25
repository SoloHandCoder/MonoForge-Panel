/// <reference types="node" />
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

import { describe, expect, it } from 'vitest';

const read = (path: string) =>
    readFileSync(fileURLToPath(new URL(path, import.meta.url)), 'utf8')
        .split(/\r?\n/)
        .join('\n');

const css = read('../../../packages/sdk/panel.css');
const tokens = read('../../../packages/sdk/theme-tokens.css');

const darkBlock = (() => {
    const start = css.indexOf('\n.dark {');

    return css.slice(start, css.indexOf('\n}', start));
})();

describe('MonoForge tokens', () => {
    it.each([
        ['--primary', '#f4f4f4'],
        ['--background', '#0a0a0a'],
        ['--card', '#101010'],
        ['--sidebar', '#0a0a0a'],
        ['--border', '#222222'],
        ['--foreground', '#ededed'],
        ['--muted-foreground', '#979797'],
        ['--success', '#3ecf7a'],
        ['--status-busy', '#eab308'],
        ['--status-offline', '#5c5c5c'],
    ])('dark sets %s to %s', (name, value) => {
        expect(darkBlock).toContain(`${name}: ${value};`);
    });

    it('uses bundled Inter Variable', () => {
        expect(tokens).toContain("--font-sans: 'Inter Variable'");
        expect(css).toContain("font-family: 'Inter Variable'");
        expect(css).toContain('/assets/fonts/inter-latin-wght-normal.woff2');
        expect(css).not.toContain('fonts.googleapis.com');
    });

    it('honours reduced motion', () => {
        expect(css).toContain('prefers-reduced-motion: reduce');
        expect(css).toContain('@utility animate-rise');
    });

    it('drops the hover lift under reduced motion, which Tailwind 4 draws with translate', () => {
        const start = css.indexOf('@media (prefers-reduced-motion: reduce)');
        const block = css.slice(start, css.indexOf('\n}', start));

        expect(block).toContain(String.raw`.hover\:-translate-y-1:hover`);
        expect(block).toContain('translate: none !important;');
    });
});
