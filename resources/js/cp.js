/**
 * Element Relations in the control panel: the field's control (Craft's embedded element index over the usages, the
 * type dropdown, what is around the list) and the replace flow (the wizard, the notice that follows the queued job,
 * Undo). A plain ES module on Craft's shared modules (the page's import map), no build step: components are written
 * as render functions. Config and texts: window.ElementRelations (ElementRelations::registerCpScript()).
 */
import { computed, createApp, defineComponent, h, onBeforeUnmount, onMounted, reactive, ref, shallowRef, Teleport } from 'vue';
import { router } from '@inertiajs/vue3';
import { actionClient, createElementSelectorModal, EmbeddedElementIndex, ModalForm, registerComponent, Select, showError, showNotice, showSuccess } from '@craftcms/cp';

const config = window.ElementRelations;
const t = (key) => config.texts[key];

/** Counts up when a replacement or rollback is done: every usage list on the page loads again. */
const refreshes = ref(0);

// the plugin's few styles (no build step, so they come with the script)
const style = document.createElement('style');
style.textContent = `
.element-relations__more { margin-top: 1rem; display: grid; gap: .5rem; }
/* the classic control panel's helper classes the plugin's HTML still names (zero specificity: Craft's own rules win) */
:where(.light), .element-relations-light { opacity: .75; }
:where(.smalltext) { font-size: .875em; }
.element-relations-utility { display: grid; gap: .75rem; justify-items: start; margin-bottom: 1.5rem; }
.element-relations-history { width: 100%; border-collapse: collapse; margin-top: .75rem; }
.element-relations-history th, .element-relations-history td { padding: .5rem .75rem .5rem 0; text-align: start; vertical-align: middle; border-bottom: 1px solid var(--c-color-border-quiet, #ddd); }
.element-relations-history__actions { display: flex; gap: .5rem; }
.element-relations__more:empty { display: none; }
/* Craft's delete dialog: the plugin's summary names the elements, so it is longer than one line */
.edm-blocker-heading craft-button::part(content), .edm-blocker-heading craft-button::part(label) { white-space: normal; text-align: start; }
.element-relations-wizard { display: grid; gap: 1.5rem; }
.element-relations-wizard__step { display: grid; gap: .5rem; justify-items: start; }
.element-relations-wizard__step h2 { display: flex; align-items: center; gap: .5rem; margin: 0; font-size: 1rem; }
.element-relations-wizard__number { display: inline-grid; place-items: center; width: 1.5rem; height: 1.5rem; border-radius: 50%; border: 1px solid var(--c-color-border-normal, currentColor); font-size: .75rem; }
.element-relations-wizard__light { margin: 0; color: var(--c-color-neutral-on-quiet, inherit); opacity: .8; font-size: .875rem; }
.element-relations-wizard__replacement, .element-relations-wizard__review { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
.element-relations-wizard__scope { display: grid; gap: .25rem; }
.element-relations-wizard__scope label { display: flex; align-items: center; gap: .5rem; }
.element-relations-wizard__usages { display: grid; gap: .25rem; margin: 0; padding: 0; list-style: none; max-height: 14rem; overflow: auto; justify-self: stretch; }
.element-relations-wizard__usage { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
`;
document.head.append(style);

/**
 * The field's control. Props as Craft gives every control; `control.props` is Ui\UsagesControl::props().
 * The field has no value: nothing in it (ticking a usage, typing in the list's search) is an edit of the element.
 */
const Usages = defineComponent({
    name: 'ElementRelationsUsages',
    props: { control: { type: Object, required: true } },
    setup(props) {
        const chosen = reactive({}); // menu param => chosen option value
        const stop = (event) => event.stopPropagation();
        // the dropdowns sit in the index's toolbar, next to its status menu (above the list while there is none)
        const root = ref(null);
        const toolbar = shallowRef(null);
        const findToolbar = () => {
            const found = root.value?.querySelector('.element-toolbar__status') ?? null;
            if (found !== toolbar.value) {
                toolbar.value = found;
            }
        };
        const observer = new MutationObserver(findToolbar);
        onMounted(() => { observer.observe(root.value, { childList: true, subtree: true }); findToolbar(); });
        onBeforeUnmount(() => observer.disconnect());

        return () => {
            const { html, index, menus, fromId, siteId } = props.control.props;
            // the list narrowed by the dropdown: each option is its own index definition
            let token = index?.token;
            for (const menu of menus) {
                token = menu.options.find((option) => option.value === (chosen[menu.param] ?? ''))?.token ?? token;
            }
            const dropdowns = menus.map((menu) => h(Select, {
                key: menu.param,
                'aria-label': menu.label,
                'data-element-relations-menu': menu.param,
                modelValue: chosen[menu.param] ?? '',
                options: menu.options.map((option) => ({ value: option.value, label: `${option.label} (${option.count})` })),
                'onUpdate:modelValue': (value) => { toolbar.value = null; chosen[menu.param] = value; },
            }));
            return h('div', { ref: root, class: 'element-relations', 'data-element-relations-from': fromId, 'data-element-relations-site': siteId, 'data-element-relations-token': token, onInput: stop, onChange: stop }, [
                menus.length ? h(Teleport, { to: toolbar.value, disabled: !toolbar.value }, dropdowns) : null,
                index ? h(EmbeddedElementIndex, { key: `${token}-${refreshes.value}`, token, elementType: index.elementType, storageKey: index.storageKey }) : null,
                html ? h('div', { class: 'element-relations__more', innerHTML: html }) : null,
            ]);
        };
    },
});
registerComponent('element-relations:usages', Usages);

/** @param {*} failure a failed request */
const fail = (failure) => showError(failure?.response?.data?.message || t('error'));
const post = (action, data) => actionClient.post(`element-relations/replace/${action}`, data).then((response) => response.data);

/**
 * Follows a queued replacement or rollback until its job is done, then shows the result.
 * @param {number} operationId
 * @param {string} runningText
 * @param {() => void} [done] called when it is done, whatever the outcome
 * @returns {Promise<Object>} the final status (ReplaceController::status())
 */
const follow = (operationId, runningText, done) => new Promise((resolve, reject) => {
    const progress = document.createElement('span'); // "40%", next to the text, while the job runs
    const notice = showNotice(runningText, { persist: true, icon: 'arrows-rotate', details: progress });
    const finish = () => { notice?.close(); refreshes.value++; done?.(); };
    const poll = () => post('status', { operationId }).then((status) => {
        if (!status.done) {
            if (status.progress !== null) {
                progress.textContent = `${Math.round(status.progress * 100)}%`;
            }
            setTimeout(poll, 1000);
            return;
        }
        finish();
        if (status.status === 'failed') {
            showError(status.message);
            reject(status);
            return;
        }
        showResult(status, done);
        resolve(status);
    }).catch((failure) => { finish(); fail(failure); reject(failure); });
    setTimeout(poll, 600);
});

/** The result, with Undo right in the notice (it stays until closed); Utilities → Element Relations has the same. */
const showResult = (status, done) => {
    if (!status.canUndo) {
        showSuccess(status.message);
        return;
    }
    const undo = Object.assign(document.createElement('craft-button'), { type: 'button', size: 'small', textContent: t('replace-undo') });
    undo.dataset.elementRelationsUndo = '';
    const result = showSuccess(status.message, { details: undo, persist: true });
    undo.addEventListener('click', () => {
        undo.loading = undo.disabled = true;
        post('rollback', { operationId: status.operationId })
            .then(() => follow(status.operationId, t('rollback-running'), done).catch(() => {}))
            .catch(fail)
            .finally(() => result?.close());
    });
};

/** The wizard: a modal with three steps (replacement, where, review); `data` is ReplaceController::wizard(). */
const Wizard = defineComponent({
    name: 'ElementRelationsWizard',
    props: { data: { type: Object, required: true }, params: { type: Object, required: true } },
    emits: ['close', 'queued'],
    setup(props, { emit }) {
        const { data } = props;
        const texts = data.texts;
        const to = ref(null); // the chosen replacement (the element selector's element info)
        const scope = ref(data.everywhere ? 'everywhere' : (data.listTotal && data.allTicked ? 'list' : 'ticked'));
        const ticked = ref(new Set(data.usages.map((usage) => usage.id)));
        const loading = ref(false);
        const count = computed(() => ({ everywhere: data.total, list: data.listTotal, ticked: ticked.value.size })[scope.value]);
        const ready = computed(() => Boolean(to.value && count.value));
        const fill = (text) => text.replace('{to}', to.value?.label ?? '').replace('{count}', String(count.value));

        const choose = (event) => {
            // the modal opens itself; `selector` is its handle once it is open
            const selector = createElementSelectorModal(data.elementType, {
                criteria: { siteId: data.siteId },
                defaultSiteId: data.siteId,
                disabledElementIds: [data.fromId],
                multiSelect: false,
                triggerElement: event.currentTarget,
                onSelect: ([element]) => { to.value = element ?? null; },
                onClose: () => selector.then((modal) => modal.destroy()),
            });
        };
        const toggle = (id, on) => {
            const next = new Set(ticked.value);
            on ? next.add(id) : next.delete(id);
            ticked.value = next;
        };
        const submit = () => {
            if (!ready.value || loading.value) {
                return;
            }
            loading.value = true;
            post('replace', { ...props.params, toId: to.value.id, scope: scope.value, sourceIds: scope.value === 'ticked' ? [...ticked.value] : [] })
                .then((result) => emit('queued', result))
                .catch(fail)
                .finally(() => { loading.value = false; });
        };

        const step = (number, title, children) => h('section', { class: 'element-relations-wizard__step' }, [
            h('h2', [h('span', { class: 'element-relations-wizard__number' }, String(number)), title]),
            ...children,
        ]);
        const light = (text, attributes = {}) => (text ? h('p', { class: 'element-relations-wizard__light', ...attributes }, text) : null);

        return () => h(ModalForm, {
            isActive: true,
            title: texts.title,
            width: 'lg',
            loading: loading.value,
            submitDisabled: !ready.value,
            submitLabel: ready.value ? fill(count.value === 1 ? texts.submitOne : texts.submitMany) : texts.submit,
            onClose: () => emit('close'),
            onSubmit: submit,
        }, () => h('div', { class: 'element-relations-wizard', 'data-element-relations-wizard': '' }, [
            step(1, texts.step1, [
                light(texts.step1Hint),
                h('div', { class: 'element-relations-wizard__replacement' }, [
                    to.value ? h('craft-chip', { 'data-element-relations-to': to.value.id }, to.value.label) : null,
                    h('craft-button', { type: 'button', 'data-element-relations-choose': '', onClick: choose }, texts.choose),
                ]),
            ]),
            step(2, texts.step2, data.everywhere ? [h('p', texts.everywhere)] : [
                data.listTotal ? h('div', { class: 'element-relations-wizard__scope' }, [['ticked', texts.scopeTicked], ['list', texts.scopeList]].map(([value, label]) => h('label', [
                    h('input', { type: 'radio', name: 'element-relations-scope', value, checked: scope.value === value, onChange: () => { scope.value = value; } }),
                    ' ', label,
                ]))) : null,
                scope.value === 'ticked' ? light(texts.step2Hint) : null,
                scope.value === 'ticked' ? h('div', { class: 'element-relations-wizard__usages' }, [
                    data.usages.length > 1 ? h('label', { class: 'element-relations-wizard__usage element-relations-wizard__usage--all' }, [
                        h('input', {
                            type: 'checkbox',
                            'data-select-all': '',
                            checked: ticked.value.size === data.usages.length,
                            indeterminate: ticked.value.size > 0 && ticked.value.size < data.usages.length,
                            onChange: (event) => { ticked.value = new Set(event.target.checked ? data.usages.map((usage) => usage.id) : []); },
                        }),
                        h('span', texts.all),
                    ]) : null,
                    ...data.usages.map((usage) => h('label', { class: 'element-relations-wizard__usage', key: usage.id }, [
                        h('input', { type: 'checkbox', 'data-usage': usage.id, checked: ticked.value.has(usage.id), onChange: (event) => toggle(usage.id, event.target.checked) }),
                        h('span', { innerHTML: usage.html }),
                        h('span', { class: 'element-relations-wizard__light' }, usage.meta),
                    ])),
                ]) : null,
            ]),
            step(3, texts.step3, [
                h('div', { class: 'element-relations-wizard__review' }, [
                    h('span', { innerHTML: data.fromHtml }),
                    h('span', { class: 'element-relations-wizard__arrow', 'aria-hidden': 'true' }, '→'),
                    to.value ? h('craft-chip', to.value.label) : h('span', { class: 'element-relations-wizard__light' }, texts.notChosen),
                ]),
                h('p', { 'data-summary': '' }, ready.value ? fill(count.value === 1 ? texts.summaryOne : texts.summaryMany) : texts.summaryIncomplete),
                light(texts.sites),
                light(texts.revisionHint),
                light(texts.background),
            ]),
        ]));
    },
});

/**
 * Opens the wizard; once it is submitted, follows the queued replacement.
 * @param {Object} params what to replace: `fromId`, `siteId` and `scope: 'everywhere'`, or the field's list (its index
 *   params, with the list's token) and the ticked `sourceIds`
 * @param {() => void} [done] called when the replacement (or its undo) is done
 * @returns {Promise<Object|null>} the replacement's final status; null when the wizard was closed
 */
const replace = (params, done) => post('wizard', params).then((data) => new Promise((resolve, reject) => {
    const host = document.body.appendChild(document.createElement('div'));
    const close = () => { app.unmount(); host.remove(); };
    const app = createApp({
        render: () => h(Wizard, {
            data,
            params,
            onClose: () => { close(); resolve(null); },
            onQueued: (result) => { close(); follow(result.operationId, t('replace-running'), done).then(resolve, reject); },
        }),
    });
    window.Cp?.$components?.install(app); // Craft's components, as in its own modals
    app.mount(host);
}), (failure) => { fail(failure); return null; });

// "Replace…" on the usages ticked in a field's list: the list's token says whose usages they are, its other index
// params which ones "all in the list" are
window.addEventListener(config.events.usages, (event) => {
    const { elementIds = [], indexParams = {} } = event.detail ?? {};
    const list = [...document.querySelectorAll('[data-element-relations-token]')].find((field) => field.dataset.elementRelationsToken === indexParams.embeddedIndexToken);
    // the whole page ticked: the wizard preselects "all in the list", the way "select all" is meant
    const allTicked = Boolean(list) && elementIds.length >= list.querySelectorAll('[data-index-id]').length;
    void replace({ ...indexParams, sourceIds: [...new Set(elementIds)], allTicked });
});

// "Replace everywhere…" on Craft's element indexes (and in the delete dialog), for one element; the page behind
// loads again when it is done
window.addEventListener(config.events.everywhere, (event) => {
    const { elementIds = [], siteId } = event.detail ?? {};
    if (elementIds.length === 1) {
        void replace({ fromId: Number(elementIds[0]), siteId, scope: 'everywhere' }, () => router.reload());
    }
});

config.replace = replace;

/**
 * A usage list wherever plain HTML goes (the delete dialog's details): `<element-relations-usages token="…">`, the
 * token of an embedded index definition.
 */
customElements.define('element-relations-usages', class extends HTMLElement {
    connectedCallback() {
        this.app = createApp({
            render: () => h(EmbeddedElementIndex, {
                key: refreshes.value,
                token: this.getAttribute('token'),
                elementType: this.getAttribute('element-type'),
                storageKey: this.getAttribute('storage-key'),
                readOnly: true,
            }),
        });
        window.Cp?.$components?.install(this.app);
        this.app.mount(this);
    }

    disconnectedCallback() {
        this.app?.unmount();
    }
});
