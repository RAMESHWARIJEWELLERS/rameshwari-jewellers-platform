(() => {
	'use strict';

	const fieldNames = ['rj_type', 'rj_object', 'rj_nonce', 'rj_intent'];

	async function freshFields(url) {
		const controller = new AbortController();
		const timeout = window.setTimeout(() => controller.abort(), 3500);

		try {
			const response = await fetch(url, {
				cache: 'no-store',
				credentials: 'same-origin',
				signal: controller.signal
			});
			const result = await response.json();
			if (response.status === 404 && result?.data?.code === 'rj_enquiry_unavailable') {
				return { unavailable: true };
			}
			const fields = response.ok && result?.success ? result.data : null;

			if (!fields || fieldNames.some(name => typeof fields[name] !== 'string' && typeof fields[name] !== 'number')) {
				return null;
			}

			return { fields, received: Date.now() };
		} catch {
			return null;
		} finally {
			window.clearTimeout(timeout);
		}
	}

	function submitForm(action, fields) {
		const form = document.createElement('form');
		form.method = 'post';
		form.action = action;
		form.hidden = true;

		for (const name of fieldNames) {
			const input = document.createElement('input');
			input.type = 'hidden';
			input.name = name;
			input.value = fields[name];
			form.append(input);
		}

		document.body.append(form);
		form.submit();
		form.remove();
	}

	function enable(link) {
		const { rjEnquiryFields, rjEnquirySubmit, rjEnquiryDwell, rjEnquiryTtl } = link.dataset;
		const dwell = Number(rjEnquiryDwell) * 1000;
		const maxAge = Number(rjEnquiryTtl) * 500;
		let pending;
		let busy = false;

		const prepare = async () => {
			const result = await freshFields(rjEnquiryFields);
			if (result?.unavailable) {
				link.hidden = true;
			}
			return result;
		};
		const warm = () => { pending ??= prepare(); };
		link.addEventListener('pointerenter', warm, { once: true });
		link.addEventListener('focus', warm, { once: true });

		link.addEventListener('click', async event => {
			if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
				return;
			}

			event.preventDefault();
			if (busy) {
				return;
			}
			busy = true;
			link.setAttribute('aria-busy', 'true');

			try {
				let prepared = pending ? await pending : await prepare();
				if (prepared?.fields && Date.now() - prepared.received >= maxAge) {
					prepared = await prepare();
				}
				pending = null;
				if (prepared?.unavailable) {
					return;
				}
				if (!prepared) {
					window.location.assign(link.href);
					return;
				}

				const remaining = dwell - (Date.now() - prepared.received);
				if (remaining > 0) {
					await new Promise(resolve => window.setTimeout(resolve, remaining));
				}
				submitForm(rjEnquirySubmit, prepared.fields);
			} finally {
				link.removeAttribute('aria-busy');
				busy = false;
			}
		});
	}

	if (typeof window.fetch === 'function' && typeof window.AbortController === 'function') {
		document.querySelectorAll('a[data-rj-enquiry-fields]').forEach(enable);
	}
})();
