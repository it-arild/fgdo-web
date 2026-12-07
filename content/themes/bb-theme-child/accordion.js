var va = jQuery;
va(function() {
	va('body').on('click', '.vixy_accordion_title', function() {
		var $parent = va(this).parent(),
			$content = va('.vixy_accordion_content', $parent);
		if( $parent.hasClass('active') ) {
			$content.slideUp();
			$parent.removeClass('active');
		} else {
			$content.slideDown();
			$parent.addClass('active');
		}
	});
});