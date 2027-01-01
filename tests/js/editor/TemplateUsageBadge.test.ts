import { describe, expect, it } from 'vitest';
import { createApp } from 'vue';
import { createI18n } from 'vue-i18n';
import TemplateUsageBadge from '../../../resources/js/Components/Editor/TemplateUsageBadge.vue';
import en from '../../../resources/js/locales/en.json';

/* AKTÍV SABLON jelzése (v1.12): írásvédett / használatban, és a használók neve. */
function text(names: string[], locked: boolean): string {
    const root = document.createElement('div');
    const app = createApp(TemplateUsageBadge, { usage: { names, locked, live: false } });
    app.use(createI18n({ legacy: false, locale: 'en', messages: { en } }));
    app.mount(root);
    const content = root.textContent ?? '';
    app.unmount();

    return content;
}

describe('TemplateUsageBadge', () => {
    it('jog nélkül írásvédett, joggal használatban', () => {
        expect(text(['Spring'], true)).toContain('Read-only');
        expect(text(['Spring'], false)).toContain('In use');
        expect(text(['Spring'], false)).toContain('Used by: Spring');
    });

    it('kettő fölött a többi száma látszik', () => {
        expect(text(['A', 'B', 'C', 'D'], false)).toContain('Used by: A, B (+2)');
    });
});
