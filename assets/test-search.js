/**
 * The test search of the AliExpress settings (D-1661): the shared button announces `taxmod:action`; the page is opened again with the
 * typed words or product id, so nothing of the settings form around it is sent.
 */
(function () {
	'use strict';

	document.addEventListener('taxmod:action', function (event) {
		if (event.detail.action !== 'taxapialiexpress-test') {
			return;
		}

		var field = document.getElementById('taxapialiexpress_test');
		var url = new URL(window.location.href);

		url.searchParams.set('taxapialiexpress_test', field ? field.value : '');
		window.location.href = url.toString();
	});
}());
