import { describe, expect, it } from 'vitest';
import { createApp, h } from 'vue';
import { createI18n } from 'vue-i18n';
import NodeConfigPanel from '../../../resources/js/Components/Journey/NodeConfigPanel.vue';
import { type CatalogDef, type Config, type Options } from '../../../resources/js/Components/Journey/catalog';
import en from '../../../resources/js/locales/en.json';

/*
 | A kampány-interakció trigger (v1.12): a kattintás az első, a megnyitás választható, de az Apple
 | MPP gépi megnyitásaira figyelmeztet.
 */
const options: Options = { templates: [], lists: [], tags: [], segments: [], forms: [], endpoints: [], campaigns: [], routes: [], fields: [] };

function panel(config: Config) {
    const root = document.createElement('div');
    const app = createApp({
        render: () =>
            h(NodeConfigPanel, {
                node: { id: 't', type: 'campaign_interaction', position: { x: 0, y: 0 }, label: '', config },
                targets: [],
                connections: {},
                options,
                catalog: {} as CatalogDef,
                stats: null,
                issues: [],
                canChooseEndpoint: false,
            }),
    });

    app.use(createI18n({ legacy: false, locale: 'en', messages: { en } }));
    app.mount(root);

    return { root, warning: () => root.querySelector('[data-testid="cfg-open-warning"]'), unmount: () => app.unmount() };
}

describe('NodeConfigPanel · kampány-interakció', () => {
    it('megnyitásnál figyelmeztet, kattintásnál és hiányzó értéknél nem', () => {
        const open = panel({ interaction: 'open' });
        expect(open.warning()?.textContent).toContain('Apple');
        open.unmount();

        for (const config of [{ interaction: 'click' }, {}]) {
            const other = panel(config);
            expect(other.warning()).toBeNull();
            other.unmount();
        }
    });
});
