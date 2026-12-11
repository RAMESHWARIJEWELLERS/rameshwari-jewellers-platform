(function (wp, window) {
	'use strict';

	const editorStore = 'core/editor';
	const noticeStore = 'core/notices';
	const noticeId = 'rj-product-save-recovery';
	const Panel = wp.editor.PluginDocumentSettingPanel || wp.editPost.PluginDocumentSettingPanel;
	const TextControl = wp.components.TextControl;
	const create = wp.element.createElement;
	let pending = null;

	function productCodePanel() {
		const meta = wp.data.useSelect(
			(select) => select(editorStore).getEditedPostAttribute('meta') || {},
			[]
		);
		const { editPost } = wp.data.useDispatch(editorStore);

		return create(
			Panel,
			{ name: 'rj-product-code', title: 'Product Code' },
			create(TextControl, {
				label: 'Product Code',
				value: meta._rj_code || '',
				onChange: (code) => editPost({ meta: { ...meta, _rj_code: code } })
			})
		);
	}

	function saveKey() {
		const bytes = window.crypto.getRandomValues(new Uint8Array(16));
		return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
	}

	function showRecovery(title, label, url) {
		wp.data.dispatch(noticeStore).createNotice('warning', title, {
			id: noticeId,
			actions: [{ label, url }]
		});
	}

	function nativeProductSave(options) {
		const method = (options.method || 'GET').toUpperCase();
		return options.data && ['POST', 'PUT', 'PATCH'].includes(method) &&
			/^\/wp\/v2\/products\/\d+(?:\?|$)/.test(options.path || '');
	}

	wp.apiFetch.use((options, next) => {
		if (!nativeProductSave(options)) {
			return next(options);
		}

		const current = wp.data.select(editorStore).getCurrentPost();
		const route = options.path.split('?')[0];
		const currentId = Number(route.split('/').pop());
		if (!current || Number(current.id) !== currentId) {
			return next(options);
		}

		const data = { ...options.data };
		const headers = { ...options.headers };
		const expected = (current.meta || {})._rj_code || '';
		const sentMeta = data.meta;
		const hasCode = sentMeta && Object.prototype.hasOwnProperty.call(sentMeta, '_rj_code');
		const codeChanged = Boolean(hasCode && sentMeta._rj_code !== expected);

		// Keep the same payload and expected code if this is the unresolved save
		// and the editor has since received newer post data through another fetch.
		const originalSignature = JSON.stringify([options.path, options.method, data]);
		if (pending && pending.originalSignature === originalSignature) {
			return sendSave(pending.options, next, pending);
		}

		if (hasCode && !codeChanged) {
			data.meta = { ...sentMeta };
			delete data.meta._rj_code;
			if (!Object.keys(data.meta).length) {
				delete data.meta;
			}
		}

		if (codeChanged) {
			headers['X-RJ-Expected-Code'] = expected;
		}

		if (codeChanged || current.status === 'auto-draft') {
			headers['X-RJ-Save-Key'] = saveKey();
			pending = { originalSignature, options: { ...options, data, headers } };
			return sendSave(pending.options, next, pending);
		}

		return next({ ...options, data, headers });
	});

	function sendSave(options, next, attempt) {
		return next(options).then((result) => {
			if (pending === attempt) {
				pending = null;
			}

			if (result && result.replayed && result.edit_url) {
				showRecovery('Your product save was recovered.', 'Open saved draft', result.edit_url );
				throw { code: 'rj_save_replayed', message: 'Your changes were saved. Open the saved draft to continue.' };
			}

			return result;
		}, (error) => {
			if (error && error.code === 'rj_stale_code') {
				showRecovery(error.message, 'Reload product', window.location.href);
			} else if (error && error.code === 'rj_save_unconfirmed' && error.data && error.data.edit_url) {
				showRecovery(error.message, 'Open saved draft', error.data.edit_url);
			}

			if (pending === attempt && error && error.data && error.data.status &&
				![500, 502, 503, 504].includes(error.data.status) && error.code !== 'rj_save_in_progress') {
				pending = null;
			}

			return Promise.reject(error);
		});
	}

	if (Panel) {
		wp.plugins.registerPlugin('rj-product-code', { render: productCodePanel });
	}
})(window.wp, window);
