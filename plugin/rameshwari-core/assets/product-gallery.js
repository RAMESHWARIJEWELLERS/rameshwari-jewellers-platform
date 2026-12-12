(function () {
	'use strict';

	function enableGallery(gallery) {
		const slides = [...gallery.querySelectorAll('.rj-gallery-slide')];
		const thumbs = [...gallery.querySelectorAll('.rj-gallery-thumb')];
		const stage = gallery.querySelector('.rj-gallery-stage');
		const dialog = gallery.querySelector('dialog');
		if (!dialog || typeof dialog.showModal !== 'function' || !slides.length) {
			return;
		}

		const image = dialog.querySelector('img');
		const position = dialog.querySelector('.rj-gallery-position');
		const zoomStage = dialog.querySelector('.rj-gallery-zoom-stage');
		const zoom = dialog.querySelector('[data-rj-gallery-action="zoom"]');
		let current = 0;

		function resetZoom() {
			zoomStage.classList.remove('rj-gallery-is-zoomed');
			zoom.setAttribute('aria-pressed', 'false');
			zoomStage.scrollTo(0, 0);
		}

		function select(index) {
			current = (index + slides.length) % slides.length;
			slides.forEach((slide, i) => { slide.hidden = i !== current; });
			thumbs.forEach((thumb, i) => {
				if (i === current) {
					thumb.setAttribute('aria-current', 'true');
				} else {
					thumb.removeAttribute('aria-current');
				}
			});

			if (dialog.open) {
				image.src = slides[current].href;
				image.alt = slides[current].querySelector('img')?.alt || '';
				position.textContent = slides[current].getAttribute('aria-label');
				resetZoom();
			}
		}

		thumbs.forEach((thumb, index) => thumb.addEventListener('click', (event) => {
			if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
			event.preventDefault();
			select(index);
		}));

		stage.addEventListener('click', (event) => {
			if (!event.target.closest('.rj-gallery-slide') || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
			event.preventDefault();
			dialog.showModal();
			select(current);
		});

		dialog.addEventListener('click', (event) => {
			const action = event.target.closest('[data-rj-gallery-action]')?.dataset.rjGalleryAction;
			if (action === 'close') dialog.close();
			if (action === 'previous') select(current - 1);
			if (action === 'next') select(current + 1);
			if (action === 'zoom') {
				const zoomed = zoomStage.classList.toggle('rj-gallery-is-zoomed');
				zoom.setAttribute('aria-pressed', String(zoomed));
				if (!zoomed) zoomStage.scrollTo(0, 0);
			}
		});

		dialog.addEventListener('keydown', (event) => {
			if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
			if (zoomStage.classList.contains('rj-gallery-is-zoomed')) return;
			event.preventDefault();
			select(current + (event.key === 'ArrowLeft' ? -1 : 1));
		});

		dialog.addEventListener('close', () => {
			resetZoom();
			slides[current].focus();
		});

		[stage, zoomStage].forEach((surface) => {
			let start;
			surface.addEventListener('touchstart', (event) => {
				start = event.touches.length === 1 ? event.touches[0] : null;
			}, { passive: true });
			surface.addEventListener('touchend', (event) => {
				if (!start || zoomStage.classList.contains('rj-gallery-is-zoomed')) return;
				const end = event.changedTouches[0];
				const x = end.clientX - start.clientX;
				const y = end.clientY - start.clientY;
				start = null;
				if (Math.abs(x) > 45 && Math.abs(x) > Math.abs(y)) {
					select(current + (x < 0 ? 1 : -1));
				}
			}, { passive: true });
			surface.addEventListener('touchcancel', () => { start = null; }, { passive: true });
		});

		resetZoom();
	}

	document.querySelectorAll('.rj-product-gallery').forEach(enableGallery);
})();
