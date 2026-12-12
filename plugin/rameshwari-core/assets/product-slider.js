(function () {
	'use strict';

	function enableSlider(slider) {
		const track = slider.querySelector('.rj-product-slider-track');
		const items = [...track.children];
		const controls = slider.querySelector('.rj-product-slider-controls');
		const previous = slider.querySelector('[data-rj-slide-previous]');
		const next = slider.querySelector('[data-rj-slide-next]');
		const pause = slider.querySelector('[data-rj-slide-pause]');
		const dots = [...slider.querySelectorAll('[data-rj-slide-position]')];
		const motion = matchMedia('(prefers-reduced-motion: reduce)');
		const desktop = matchMedia('(min-width: 768px) and (pointer: fine) and (hover: hover)');
		const loop = slider.hasAttribute('data-rj-loop');
		let positions = [];
		let stopped = false;
		let timer;

		const direction = () => getComputedStyle(track).direction === 'rtl' ? -1 : 1;
		const current = () => positions.reduce((best, offset, index) =>
			Math.abs(offset - Math.abs(track.scrollLeft)) < Math.abs(positions[best] - Math.abs(track.scrollLeft))
				? index : best, 0);

		function show(index) {
			const target = loop ? (index + positions.length) % positions.length : Math.max(0, Math.min(index, positions.length - 1));
			track.scrollTo({ left: direction() * positions[target], behavior: motion.matches ? 'auto' : 'smooth' });
		}

		function updateControls() {
			const index = current();
			if (previous) previous.disabled = !loop && index === 0;
			if (next) next.disabled = !loop && index === positions.length - 1;
			dots.forEach((dot, i) => {
				dot.hidden = i >= positions.length;
				if (i === index) dot.setAttribute('aria-current', 'true');
				else dot.removeAttribute('aria-current');
			});
		}

		function updateAutoplay() {
			clearInterval(timer);
			if (!pause) return;
			pause.hidden = stopped || !desktop.matches || motion.matches || positions.length < 2;
			if (pause.hidden) return;
			timer = setInterval(() => {
				const box = slider.getBoundingClientRect();
				if (document.hidden || box.bottom <= 0 || box.top >= innerHeight) return;
				const index = current();
				if (!loop && index === positions.length - 1) stopAutoplay();
				else show(index + 1);
			}, 7000);
		}

		function stopAutoplay() {
			stopped = true;
			updateAutoplay();
		}

		function measure() {
			const edge = direction() === -1 ? 'right' : 'left';
			const initial = items[0].getBoundingClientRect()[edge];
			const maximum = Math.max(0, track.scrollWidth - track.clientWidth);
			positions = [...new Set(items.map(item => Math.min(maximum, Math.round(Math.abs(item.getBoundingClientRect()[edge] - initial)))))];
			if (controls) controls.hidden = positions.length < 2;
			updateControls();
			updateAutoplay();
		}

		previous?.addEventListener('click', () => show(current() - 1));
		next?.addEventListener('click', () => show(current() + 1));
		dots.forEach((dot, index) => dot.addEventListener('click', () => show(index)));
		pause?.addEventListener('click', () => {
			stopAutoplay();
			track.focus();
		});
		slider.addEventListener('pointerdown', event => {
			if (!pause?.contains(event.target)) stopAutoplay();
		});
		slider.addEventListener('focusin', event => {
			if (!pause?.contains(event.target)) stopAutoplay();
		});
		track.addEventListener('keydown', event => {
			if (event.target !== track || !['ArrowLeft', 'ArrowRight'].includes(event.key)) return;
			event.preventDefault();
			show(current() + direction() * (event.key === 'ArrowRight' ? 1 : -1));
		});
		track.addEventListener('scroll', updateControls, { passive: true });
		desktop.addEventListener('change', updateAutoplay);
		motion.addEventListener('change', updateAutoplay);
		new ResizeObserver(measure).observe(track);
		measure();
	}

	document.querySelectorAll('.rj-product-slider').forEach(enableSlider);
})();
