<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { VtBanner, VtButton, VtField, VtPageHeader, VtSelect, VtTextarea } from '@venture-co-group/ui';
import { computed, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import VmCard from '../../Components/Form/VmCard.vue';
import VmForm from '../../Components/Form/VmForm.vue';
import VmFormSection from '../../Components/Form/VmFormSection.vue';
import VmIcon from '../../Components/Shell/VmIcon.vue';
import AppLayout from '../../Layouts/AppLayout.vue';
import { useFormat } from '../../composables/useFormat';

/**
 * WORKSPACE-BEÁLLÍTÁSOK (v1.12 · 1. csomag) — időzóna és postai cím.
 *
 * A postai cím nélkül a kampány nem indítható. A MÁR elkészült sablonokba a helyőrző cím bele van
 * írva: a mentés után ezeket külön, kifejezett művelet cseréli. Validálni a szerver validál.
 */
const props = defineProps<{
    settings: { timezone: string; postalAddress: string };
    workspaceName: string;
    timezones: string[];
    placeholderTemplates: number;
    addressMax: number;
}>();

const page = usePage<{ errors: Record<string, string> }>();
const { t } = useI18n({ useScope: 'global' });
const format = useFormat();

const form = reactive({ timezone: props.settings.timezone, postal_address: props.settings.postalAddress });
const saving = ref(false);
const applying = ref(false);
const errors = computed(() => page.props.errors ?? {});

// A csere a MENTETT címet írja be: mentetlen módosításnál tiltva, különben a régi cím kerülne a sablonokba.
const dirty = computed(() => form.postal_address !== props.settings.postalAddress);

const timezoneOptions = computed(() => [
    { value: '', label: t('workspaceSettings.timezoneNone') },
    ...props.timezones.map((zone) => ({ value: zone, label: zone })),
]);

function save(): void {
    saving.value = true;
    router.put('/settings/workspace', { ...form }, {
        preserveScroll: true,
        // A szerver normalizálja a címet (sorok, szóközök): a mező a mentett alakot mutatja.
        onSuccess: () => Object.assign(form, { timezone: props.settings.timezone, postal_address: props.settings.postalAddress }),
        onFinish: () => (saving.value = false),
    });
}

function applyAddress(): void {
    applying.value = true;
    router.post('/settings/workspace/apply-address', {}, { preserveScroll: true, onFinish: () => (applying.value = false) });
}
</script>

<template>
    <AppLayout>
        <VtPageHeader :overline="t('nav.settings')" :title="t('workspaceSettings.title')" :description="t('workspaceSettings.lead', { name: workspaceName })" data-testid="workspace-settings-head">
            <template #actions>
                <VtButton :loading="saving" :disabled="saving" data-testid="workspace-settings-save" @click="save"><VmIcon name="save" /> {{ t('workspaceSettings.save') }}</VtButton>
            </template>
        </VtPageHeader>

        <VtBanner v-if="Object.keys(errors).length" tone="danger" role="alert" data-testid="workspace-settings-errors">{{ t('workspaceSettings.saveFailed') }}</VtBanner>

        <VtBanner v-else-if="settings.postalAddress === ''" tone="warning" data-testid="workspace-address-missing">{{ t('workspaceSettings.addressMissing') }}</VtBanner>

        <VmCard>
            <VmForm novalidate @submit.prevent="save">
                <VmFormSection>
                    <VtField :label="t('workspaceSettings.timezone')" :hint="t('workspaceSettings.timezoneHint')" :error="errors.timezone">
                        <VtSelect v-model="form.timezone" :options="timezoneOptions" data-testid="workspace-timezone" />
                    </VtField>

                    <VtField :label="t('workspaceSettings.address')" :hint="t('workspaceSettings.addressHint')" :error="errors.postal_address">
                        <VtTextarea v-model="form.postal_address" :rows="4" :maxlength="addressMax" autocomplete="street-address" data-testid="workspace-address" />
                    </VtField>
                </VmFormSection>
            </VmForm>
        </VmCard>

        <VmCard v-if="placeholderTemplates > 0 && settings.postalAddress !== ''" :title="t('workspaceSettings.applyTitle')" data-testid="workspace-apply-card">
            <p>{{ t('workspaceSettings.applyText', { count: format.number(placeholderTemplates) }) }}</p>
            <address class="vm-ws-address" data-testid="workspace-apply-preview">{{ settings.postalAddress }}</address>
            <p v-if="dirty" data-testid="workspace-apply-dirty">{{ t('workspaceSettings.applyDirty') }}</p>
            <div class="vm-cluster">
                <VtButton variant="secondary" :loading="applying" :disabled="applying || dirty" data-testid="workspace-apply-address" @click="applyAddress">{{ t('workspaceSettings.apply') }}</VtButton>
            </div>
        </VmCard>
    </AppLayout>
</template>

<style scoped>
.vm-ws-address {
    margin: var(--vt-space-2) 0;
    white-space: pre-line;
    overflow-wrap: anywhere;
    color: var(--vt-text-secondary);
}
</style>
