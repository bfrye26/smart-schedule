/* global wp, SmartScheduleUI, SmartScheduleData */
/**
 * Gutenberg integration for the existing Publish / Date row.
 *
 * WordPress 7.2 renders the document inspector with DataFormPostSummary
 * (.editor-post-summary -> .dataforms-layouts-panel__field-trigger-icon for the
 * Date field); WordPress 6.6-7.1 renders PostSchedulePanel with
 * .editor-post-schedule__dialog-toggle. Capture either toggle in the capture
 * phase before React's delegated handler, and open our accessible anchored
 * picker. If WordPress changes both markups, its own control remains intact.
 */
(function (window, document) {
    'use strict';
    if (!window.wp || !wp.data || !window.SmartScheduleUI) { return; }
    var __ = (wp.i18n && wp.i18n.__) ? wp.i18n.__ : function (s) { return s; };

    var LEGACY_SELECTOR = '.editor-post-schedule__dialog-toggle';
    var DATAFORM_SUMMARY = '.editor-post-summary';
    var DATAFORM_TRIGGER = '.dataforms-layouts-panel__field-trigger';
    var DATAFORM_BUTTON = '.dataforms-layouts-panel__field-trigger-icon';
    var DATAFORM_LABEL = '.dataforms-layouts-panel__field-label';
    var cfg = window.SmartScheduleData || {};
    var DATE_LABEL = cfg.dateFieldLabel || 'Date';
    var EDIT_DATE_LABELS = [
        cfg.editDateLabel || 'Edit Date',
        cfg.editDateErrorLabel || 'Edit Date (has errors)'
    ];
    var active = null;
    var pending = null;
    var awaitingSave = false;
    var lastSaving = false;
    var warnedMissingToggle = false;
    var missingChecks = 0;

    function isDateDataFormButton(button) {
        if (!button || !button.closest || !button.closest(DATAFORM_SUMMARY)) { return false; }
        var aria = (button.getAttribute('aria-label') || '').trim();
        if (aria && EDIT_DATE_LABELS.indexOf(aria) >= 0) { return true; }
        var row = button.closest(DATAFORM_TRIGGER);
        var label = row && row.querySelector(DATAFORM_LABEL);
        return !!(label && label.textContent.trim() === DATE_LABEL);
    }
    function resolveToggle(target) {
        if (!target || !target.closest) { return null; }
        var legacy = target.closest(LEGACY_SELECTOR);
        if (legacy) { return legacy; }
        var dfBtn = target.closest(DATAFORM_BUTTON);
        if (dfBtn && isDateDataFormButton(dfBtn)) { return dfBtn; }
        return null;
    }
    function findToggle() {
        var legacy = document.querySelector(LEGACY_SELECTOR);
        if (legacy) { return legacy; }
        var buttons = document.querySelectorAll(DATAFORM_SUMMARY + ' ' + DATAFORM_BUTTON);
        for (var i = 0; i < buttons.length; i++) {
            if (isDateDataFormButton(buttons[i])) { return buttons[i]; }
        }
        return null;
    }

    function editorStore() { return wp.data.select('core/editor'); }
    function utcString(value) {
        if (typeof value !== 'string' || !/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?Z?$/.test(value)) { return ''; }
        var clean = value.replace(/\.\d+Z?$/, '');
        return clean.endsWith('Z') ? clean : clean + 'Z';
    }
    function postState() {
        var store = editorStore();
        if (!store || !store.getEditedPostAttribute || !store.getCurrentPostId) { return null; }
        var status = store.getEditedPostAttribute('status') || 'draft';
        var editedUTC = utcString(store.getEditedPostAttribute('date_gmt'));
        // A null edited date is the Now reset, not yet saved: the picker opens on
        // the present instead of the superseded saved date.
        var editedDate = store.getEditedPostAttribute('date');
        var savedUTC = utcString(store.getCurrentPostAttribute('date_gmt'));
        return {
            id: store.getCurrentPostId() || SmartScheduleData.postId || 0,
            status: status,
            utc: (pending && pending.utc) || (editedDate === null ? 'now' : editedUTC || savedUTC),
            savedUTC: savedUTC,
            // A draft date set on purpose (for example a backdate) is not
            // floating and must reopen as is; unknown means floating.
            floating: !pending && (typeof store.isEditedPostDateFloating === 'function' ? !!store.isEditedPostDateFloating() : true)
        };
    }
    function notice(level, text) {
        var store = wp.data.dispatch('core/notices');
        if (store && store.createNotice) {
            store.createNotice(level, text, {type:'snackbar', isDismissible:true});
        }
    }
    // The integration relies on Gutenberg's publish-date toggle markup (either
    // WordPress 7.2+'s DataForm Date field or the legacy PostSchedulePanel).
    // If a future editor release renames both, fail loudly (console + one admin
    // notice) instead of silently reverting to the native picker.
    function watchToggle() {
        if (warnedMissingToggle) { return; }
        if (findToggle()) {
            window.clearInterval(watchTimer);
            return;
        }
        var editorReady = wp.data.select('core/editor') && wp.data.select('core/editor').getCurrentPostId;
        if (!editorReady || !wp.data.select('core/editor').getCurrentPostId()) { return; }
        // WordPress 7.2 loads DataForm entity fields asynchronously; give the
        // inspector a few ticks to finish mounting before warning.
        var summary = document.querySelector(DATAFORM_SUMMARY);
        var hasAnyTrigger = !!(summary && summary.querySelector(DATAFORM_TRIGGER));
        missingChecks++;
        if (!hasAnyTrigger && missingChecks < 5) { return; }
        warnedMissingToggle = true;
        window.clearInterval(watchTimer);
        if (window.console && console.warn) { console.warn('Smart Schedule: the Gutenberg publish-date toggle was not found. The native picker remains active; the plugin may need an update for this WordPress version.'); }
        notice('warning', __('Smart Schedule could not find the editor publish-date control. The native WordPress picker is being used instead.', 'smart-schedule'));
    }
    var watchTimer = window.setInterval(watchToggle, 2000);
    window.setTimeout(function () { window.clearInterval(watchTimer); }, 30000);
    function stopNative(event) {
        event.preventDefault();
        event.stopPropagation();
        if (typeof event.stopImmediatePropagation === 'function') { event.stopImmediatePropagation(); }
    }
    function clearActive() { active = null; }
    function openFor(button) {
        var post = postState();
        if (!post) { return false; }
        if (active) {
            var previous = active;
            previous.close();
            active = null;
            if (previous.anchor === button) { return true; }
        }
        active = SmartScheduleUI.open({
            inline: true,
            anchor: button,
            postId: post.id,
            status: post.status,
            utc: post.utc,
            floating: post.floating,
            onClose: clearActive,
            onNow: function () {
                var dispatch = wp.data.dispatch('core/editor');
                if (!dispatch || !dispatch.editPost) { throw new Error(__('WordPress editor is not ready.', 'smart-schedule')); }
                // Same edit as the native popover's Now action: a null date returns
                // the post to "Immediately" and WordPress stamps the real time when
                // it is saved. A UTC intent staged by an earlier Apply is cleared in
                // the same edit; left in place it fails the server's date check.
                dispatch.editPost({date:null, smart_schedule_utc_intent:''});
                pending = null;
                awaitingSave = false;
                var current = postState();
                notice('info', current && (current.status === 'publish' || current.status === 'private') ? __('Publication date reset to now. Click Update to save the change.', 'smart-schedule') : __('Publishing time reset to now. WordPress will publish immediately instead of scheduling.', 'smart-schedule'));
            },
            onApply: function (result) {
                var dispatch = wp.data.dispatch('core/editor');
                if (!dispatch || !dispatch.editPost) { throw new Error(__('WordPress editor is not ready.', 'smart-schedule')); }
                var latest = postState();
                if (latest && (latest.status === 'publish' || latest.status === 'private') && result.future) {
                    throw new Error(__('Choose a past publication date. To republish at a future date, first move this article to draft.', 'smart-schedule'));
                }
                // The REST intent resolves DST folds when site-local wall time repeats.
                dispatch.editPost({
                    date: result.site.iso_local,
                    date_gmt: result.utc.slice(0, 19),
                    smart_schedule_utc_intent: result.utc
                });
                pending = {utc:result.utc, site:result.site.iso_local};
                awaitingSave = true;
                var live = latest && (latest.status === 'publish' || latest.status === 'private');
                notice('info', live ? __('Publication date staged. Click Update to save the change.', 'smart-schedule')
                    : !result.future ? (latest && latest.status === 'future'
                        ? __('Backdate staged. Saving publishes this post immediately with the earlier date.', 'smart-schedule')
                        : __('Backdate staged. Click Publish to publish with this date, or Save draft to keep it for later.', 'smart-schedule'))
                    : __('Publishing time staged. Click Schedule or Update to save the post.', 'smart-schedule'));
            }
        });
        active.anchor = button;
        return true;
    }

    // WordPress renders this button dynamically. Delegating in capture phase
    // also covers toggles mounted after the plugin enqueues.
    document.addEventListener('click', function (event) {
        var button = resolveToggle(event.target);
        if (!button || !button.isConnected) { return; }
        var post = postState();
        if (!post) { return; }
        stopNative(event);
        try { openFor(button); }
        catch (err) { notice('error', __('Smart Schedule could not open:', 'smart-schedule') + ' ' + (err.message || __('Unknown error', 'smart-schedule'))); }
    }, true);

    // If a user edits or clears the native date elsewhere after staging (for
    // example changing Status away from Scheduled in WP 7.2's DataForm), do not
    // let the previous intent silently override or conflict with that change.
    var unsubscribe = wp.data.subscribe(function () {
        var store = editorStore();
        if (!store || !store.getEditedPostAttribute) { return; }
        var editedDate = store.getEditedPostAttribute('date');
        if (pending && (!editedDate || editedDate.slice(0, 19) !== pending.site)) {
            pending = null;
            awaitingSave = false;
            wp.data.dispatch('core/editor').editPost({smart_schedule_utc_intent:''});
        }
        if (!awaitingSave || !store.isSavingPost) { return; }
        var saving = !!store.isSavingPost();
        var autosaving = store.isAutosavingPost && store.isAutosavingPost();
        if (saving && !autosaving) { lastSaving = true; }
        else if (lastSaving && !saving && !autosaving) {
            lastSaving = false;
            var saved = utcString(store.getCurrentPostAttribute('date_gmt'));
            if (saved && pending && Date.parse(saved) === Date.parse(pending.utc)) {
                var savedStatus = store.getCurrentPostAttribute('status');
                // A future date saved with Save draft is not a schedule: nothing
                // publishes it. Say so instead of reporting a verified success.
                if ((savedStatus === 'draft' || savedStatus === 'pending' || savedStatus === 'auto-draft') && Date.parse(saved) > Date.now()) {
                    notice('warning', __('Date saved, but this post is still a draft and is NOT scheduled. Click Schedule to schedule it.', 'smart-schedule'));
                } else {
                    notice('success', __('Publication date saved and UTC time verified.', 'smart-schedule'));
                }
                pending = null;
                awaitingSave = false;
                // REST's nonpersistent field reads back as empty on the next response.
                // Do not dispatch another edit after a successful save (would re-dirty the post).
            } else {
                notice('warning', __('WordPress saved, but Smart Schedule could not verify the UTC time. Review the post before leaving.', 'smart-schedule'));
            }
        }
    });
    // Keep subscription alive through the editor session; it is disposed on unload.
    window.addEventListener('beforeunload', function () { unsubscribe(); window.clearInterval(watchTimer); }, {once:true});
})(window, document);
