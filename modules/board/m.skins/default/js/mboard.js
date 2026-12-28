function completeInsertComment(ret_obj)
{
	var error = ret_obj.error;
	var message = ret_obj.message;
	var mid = ret_obj.mid;
	var document_srl = ret_obj.document_srl;
	var comment_srl = ret_obj.comment_srl;

	var url = current_url.setQuery('mid',mid).setQuery('document_srl',document_srl).setQuery('act','');
	if(comment_srl) url = url.setQuery('rnd',comment_srl)+"#comment_"+comment_srl;

	location.href = url;
}

function completeDocumentInserted(ret_obj)
{
	var error = ret_obj.error;
	var message = ret_obj.message;
	var mid = ret_obj.mid;
	var document_srl = ret_obj.document_srl;
	var category_srl = ret_obj.category_srl;

	var url;
	if(!document_srl)
	{
		url = current_url.setQuery('mid',mid).setQuery('act','');
	}
	else
	{
		url = current_url.setQuery('mid',mid).setQuery('document_srl',document_srl).setQuery('act','');
	}
	if(category_srl) url = url.setQuery('category',category_srl);

	location.href = url;
}

function completeGetPage(ret_val)
{
	jQuery("#cl").remove();
	jQuery("#clpn").remove();
	jQuery("#clb").parent().after(ret_val.html);
}

// exec_json does not return the request or report transport errors to its caller.
var loadPage = (function($) {
	var capture;

	// Requests with global events disabled do not emit ajaxSend.
	$.ajaxPrefilter('json', function(options, original, xhr) {
		if(capture && !options.global) capture(null, xhr, options);
	});

	return function(document_srl, page) {
		var anchor = $('#clb');
		var params = {cpage: page, document_srl: document_srl, mid: current_mid};
		var xhr;
		anchor.data('commentRequest', params).data('commentLoading', true);

		function watch(event, request, options) {
			if(/(?:^|&)act=getBoardCommentPage(?:&|$)/.test(options.data)) xhr = request;
		}

		function finish() {
			if(anchor.data('commentRequest') !== params) return false;
			anchor.removeData('commentLoading');
			return true;
		}

		capture = watch;
		$(document).on('ajaxSend', watch);
		try {
			$.exec_json('board.getBoardCommentPage', params, function(response) {
				if(finish() && response && typeof response.html === 'string' && /<(ul|ol|div)\b[^>]*\sid=["']cl["'][^>]*>[\s\S]*<\/\1>/i.test(response.html)) {
					completeGetPage(response);
				}
			}, finish);
		} finally {
			$(document).off('ajaxSend', watch);
			capture = null;
			if(xhr && xhr.readyState) xhr.always(finish);
			else finish();
		}
	};
})(jQuery);

function completeDeleteComment(ret_obj)
{
	var error = ret_obj.error;
	var message = ret_obj.message;
	var mid = ret_obj.mid;
	var document_srl = ret_obj.document_srl;
	var page = ret_obj.page;

	var url = current_url.setQuery('mid',mid).setQuery('document_srl',document_srl).setQuery('act','');
	if(page) url = url.setQuery('page',page);

	location.href = url;
}

function completeDeleteDocument(ret_obj)
{
	var error = ret_obj.error;
	var message = ret_obj.message;
	var mid = ret_obj.mid;
	var page = ret_obj.page;

	var url = current_url.setQuery('mid',mid).setQuery('act','').setQuery('document_srl','');
	if(page) url = url.setQuery('page',page);

	location.href = url;
}

