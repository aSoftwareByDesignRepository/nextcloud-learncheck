(function () {
	'use strict';
	if (!window.LRC) return;
	var courseId = document.querySelector('.lrc-learn').dataset.courseId;
	location.replace(LRC.appBase() + '/course/' + courseId);
})();
