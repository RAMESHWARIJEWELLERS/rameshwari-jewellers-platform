(() => {
	'use strict';

	function init(section) {
		const track = section.querySelector('.rj-reel-track');
		const links = [...track.querySelectorAll('.rj-reel-watch')];
		const dialog = section.querySelector('.rj-reel-dialog');
		const player = dialog.querySelector('.rj-reel-player');
		const counter = dialog.querySelector('.rj-reel-counter');
		const caption = dialog.querySelector('.rj-reel-current-caption');
		const source = dialog.querySelector('.rj-reel-source-link');
		const controls = section.querySelector('.rj-reel-rail-controls');
		const motion = matchMedia('(prefers-reduced-motion: reduce)');
		let index = 0;
		let opener;
		let touchStart;

		function show(position) {
			index = (position + links.length) % links.length;
			const link = links[index];
			const { rjKind, rjMedia, rjPoster, rjCaption } = link.dataset;
			counter.textContent = (index + 1) + ' / ' + links.length;
			caption.textContent = rjCaption;
			caption.hidden = !rjCaption;
			source.href = link.href;
			player.replaceChildren();
			if (rjKind === 'video') {
				const video = document.createElement('video');
				video.controls = true;
				video.playsInline = true;
				video.muted = true;
				video.preload = 'none';
				if (rjPoster) video.poster = rjPoster;
				video.src = rjMedia;
				player.append(video);
				if (section.hasAttribute('data-rj-reel-autoplay') && !motion.matches) {
					video.play().catch(() => {});
				}
			} else if (rjKind === 'embed') {
				const iframe = document.createElement('iframe');
				iframe.title = link.getAttribute('aria-label');
				iframe.referrerPolicy = 'strict-origin-when-cross-origin';
				iframe.allowFullscreen = true;
				iframe.src = rjMedia;
				player.append(iframe);
			}
		}

		if (typeof dialog.showModal === 'function' && links.length) {
			for (const [position, link] of links.entries()) {
				link.addEventListener('click', event => {
					if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || link.dataset.rjKind === 'link') return;
					event.preventDefault();
					opener = link;
					dialog.showModal();
					show(position);
				});
			}
		}

		section.addEventListener('click', event => {
			const action = event.target.closest('[data-rj-reel-action]')?.dataset.rjReelAction;
			if (action === 'close') dialog.close();
			if (action === 'prev') show(index - 1);
			if (action === 'next') show(index + 1);
			if (action === 'rail-prev' || action === 'rail-next') {
				const rtl = getComputedStyle(track).direction === 'rtl' ? -1 : 1;
				track.scrollBy({
					left: rtl * track.clientWidth * (action === 'rail-next' ? 1 : -1),
					behavior: motion.matches ? 'auto' : 'smooth'
				});
			}
		});

		dialog.addEventListener('keydown', event => {
			if (event.target.tagName === 'VIDEO' || !['ArrowUp', 'ArrowDown'].includes(event.key)) return;
			event.preventDefault();
			show(index + (event.key === 'ArrowDown' ? 1 : -1));
		});
		player.addEventListener('touchstart', event => {
			touchStart = event.touches.length === 1 ? event.touches[0] : null;
		}, { passive: true });
		player.addEventListener('touchend', event => {
			const end = event.changedTouches[0];
			if (!touchStart || !end) return;
			const x = end.clientX - touchStart.clientX;
			const y = end.clientY - touchStart.clientY;
			touchStart = null;
			if (Math.abs(y) > 50 && Math.abs(y) > Math.abs(x)) show(index + (y < 0 ? 1 : -1));
		}, { passive: true });
		player.addEventListener('touchcancel', () => { touchStart = null; });
		dialog.addEventListener('close', () => {
			player.replaceChildren();
			touchStart = null;
			opener?.focus();
		});

		if (controls) {
			const measure = () => { controls.hidden = track.scrollWidth <= track.clientWidth + 1; };
			new ResizeObserver(measure).observe(track);
			measure();
		}
	}

	document.querySelectorAll('.rj-reels').forEach(init);
})();
