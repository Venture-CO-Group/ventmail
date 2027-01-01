<script setup lang="ts">
import { VtBadge } from '@venture-co-group/ui';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

/*
 | AKTÍV SABLON jelzése (v1.12): írásvédett (nincs közzétételi jog) vagy használatban. A szerver dönt
 | (`TemplateUsage::activeUses`), ez csak megmutatja — a szerkesztő sávja (D143) ugyanezt mondja.
 */
export interface TemplateUsage {
    names: string[];
    locked: boolean;
    /** Van rögzítetlen (v1.12 előtt élesített) küldés: arra a módosítás azonnal hat. */
    live: boolean;
}

const props = defineProps<{ usage: TemplateUsage }>();
const { t } = useI18n();

const shown = 2;
const uses = computed(() => {
    const names = props.usage.names.slice(0, shown).join(', ');
    const more = props.usage.names.length - shown;

    return more > 0 ? t('templateUsage.usedByMore', { names, count: more }) : t('templateUsage.usedBy', { names });
});
</script>

<template>
    <span class="vm-cluster" data-testid="template-usage" :data-locked="usage.locked ? 'true' : 'false'">
        <VtBadge :tone="usage.locked ? 'warning' : 'accent'">{{ usage.locked ? t('templateUsage.locked') : t('templateUsage.active') }}</VtBadge>
        <small class="vm-truncate" :title="usage.names.join(', ')">{{ uses }}</small>
    </span>
</template>
