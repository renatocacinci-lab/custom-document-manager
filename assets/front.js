(function () {
	'use strict';
	document.querySelectorAll('.cdm-docs').forEach(function (root) {
		var input = root.querySelector('.cdm-search');
		if (!input) return;
		input.addEventListener('input', function () {
			var q = input.value.trim().toLowerCase(), any = false;
			root.querySelectorAll('.cdm-item').forEach(function (li) {
				var show = !q || li.getAttribute('data-search').indexOf(q) !== -1;
				li.hidden = !show;
				if (show) any = true;
			});
			root.querySelectorAll('.cdm-group').forEach(function (g) {
				g.hidden = !g.querySelector('.cdm-item:not([hidden])');
			});
			root.querySelector('.cdm-noresults').hidden = any;
		});
	});
})();
