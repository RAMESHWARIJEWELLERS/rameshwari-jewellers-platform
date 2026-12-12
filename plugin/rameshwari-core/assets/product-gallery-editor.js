(function (wp) {
	'use strict';

	const { createElement: el, useMemo, useState } = wp.element;
	const { Button, Notice } = wp.components;
	const { MediaUpload, MediaUploadCheck } = wp.blockEditor;
	const { __, sprintf } = wp.i18n;
	const Panel = wp.editor.PluginDocumentSettingPanel || wp.editPost.PluginDocumentSettingPanel;
	const store = 'core/editor';
	const maxPhotos = 12;

	function idsFrom(meta) {
		const ids = Array.isArray(meta._rj_gallery) ? meta._rj_gallery : [];
		return [...new Set(ids.map(Number).filter((id) => Number.isSafeInteger(id) && id > 0))];
	}

	function GalleryPanel() {
		const stored = wp.data.useSelect((select) => select(store).getEditedPostAttribute('meta')?._rj_gallery, []);
		const ids = useMemo(() => idsFrom({ _rj_gallery: stored }), [stored]);
		const photos = wp.data.useSelect((select) => ids.map((id) => select('core').getMedia(id)), [ids]);
		const [limitNotice, setLimitNotice] = useState(false);
		const { editPost } = wp.data.useDispatch(store);

		function change(transform) {
			const meta = wp.data.select(store).getEditedPostAttribute('meta') || {};
			const current = idsFrom(meta);
			const next = transform([...current]);
			if (current.length !== next.length || current.some((id, index) => id !== next[index])) {
				editPost({ meta: { ...meta, _rj_gallery: next } });
			}
		}

		function add(selection) {
			const selected = Array.isArray(selection) ? selection : [selection];
			change((current) => {
				const merged = [...new Set([...current, ...selected.map((file) => Number(file?.id))])]
					.filter((id) => Number.isSafeInteger(id) && id > 0);
				setLimitNotice(merged.length > maxPhotos);
				return merged.slice(0, maxPhotos);
			});
		}

		function move(id, direction) {
			change((current) => {
				const index = current.indexOf(id);
				const target = index + direction;
				if (index >= 0 && target >= 0 && target < current.length) {
					[current[index], current[target]] = [current[target], current[index]];
				}
				return current;
			});
		}

		return el(Panel, { name: 'rj-product-gallery', title: __('Product Gallery', 'rameshwari') },
			el('p', null, sprintf(__('%1$d of %2$d gallery photos. Set the main photo in Featured image.', 'rameshwari'), ids.length, maxPhotos)),
			limitNotice && el(Notice, { status: 'warning', isDismissible: true, onRemove: () => setLimitNotice(false) },
				__('Only the first 12 gallery photos were added.', 'rameshwari')),
			ids.length > 0 && el('ol', null, ids.map((id, index) => {
				const photo = photos[index];
				const title = wp.htmlEntities.decodeEntities(photo?.title?.rendered || '');
				const label = sprintf(__('Photo %d', 'rameshwari'), index + 1);
				const src = photo?.media_details?.sizes?.thumbnail?.source_url || photo?.source_url;
				return el('li', { key: id },
					src && el('img', { src, alt: '', width: 60, height: 60, style: { objectFit: 'cover' } }),
					el('p', null, title || label),
					el(Button, { variant: 'tertiary', disabled: index === 0, 'aria-label': sprintf(__('Move photo %d earlier', 'rameshwari'), index + 1), onClick: () => move(id, -1) }, __('Move up', 'rameshwari')),
					el(Button, { variant: 'tertiary', disabled: index === ids.length - 1, 'aria-label': sprintf(__('Move photo %d later', 'rameshwari'), index + 1), onClick: () => move(id, 1) }, __('Move down', 'rameshwari')),
					el(Button, { variant: 'tertiary', isDestructive: true, 'aria-label': sprintf(__('Remove photo %d', 'rameshwari'), index + 1), onClick: () => change((current) => current.filter((photoId) => photoId !== id)) }, __('Remove', 'rameshwari'))
				);
			})),
			el(MediaUploadCheck, null, el(MediaUpload, {
				allowedTypes: ['image'],
				multiple: true,
				onSelect: add,
				render: ({ open }) => el(Button, { variant: 'secondary', disabled: ids.length >= maxPhotos, onClick: open },
					__('Add gallery photos', 'rameshwari'))
			}))
		);
	}

	if (Panel && MediaUpload && MediaUploadCheck) {
		wp.plugins.registerPlugin('rj-product-gallery', { render: GalleryPanel });
	}
})(window.wp);
