(() => {
	const queue = window.mjLayeredCacheQueue || [];
	for (const { url, action, nonce } of queue.splice(0)) {
		fetch(url, {
			method: 'POST',
			credentials: 'same-origin',
			body: new URLSearchParams({ action, nonce }),
		}).then(response => {
			if (!response.ok) throw new Error(`HTTP ${response.status}`);
		}).catch(error => console.warn('Cache sync failed:', error));
	}
})();
