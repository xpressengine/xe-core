/**
 * @file   modules/trash/js/trash_admin.js
 * @author XEHub (developers@xpressengine.com)
 * @brief  trash 모듈의 관리자용 javascript
 **/


/* 휴지통 비우기 후 */
function completeEmptyTrash(ret_obj) {
    var error = ret_obj['error'];
    var message = ret_obj['message'];

	alert(message);
	if(error == '0') window.location.reload();
}

function goRestore(trash_srl)
{
	if(confirm(confirm_restore_msg))
	{
		var params = {'trash_srl':trash_srl};
		exec_xml('admin', 'procTrashAdminRestore', params, completeRestore);
	}
}

function completeRestore(ret_obj)
{
    var error = ret_obj['error'];
    var message = ret_obj['message'];

	alert(message);
	if(error == '0') window.location.reload();
}

var trashListRequest = 0;
function getTrashList()
{
	var request = ++trashListRequest;
	jQuery('#trashManageListTable>tbody').empty();
	jQuery('#selectedTrashCount').text(0);
	jQuery('#fo_list :submit').prop('disabled', true);
	var trashListTable = jQuery('#trashListTable');
	var cartList = [];
	trashListTable.find(':checkbox[name=cart]').each(function(){
		if(this.checked) cartList.push(this.value); 
	});

    var params = new Array();
    var response_tags = ['error','message', 'trash_list'];
	params["trash_srls"] = cartList.join(",");

    exec_xml('trash','procTrashAdminGetList',params, function(result, tags){
		if(request === trashListRequest) completeGetTrashList(result, tags);
	}, response_tags);
}

function completeGetTrashList(ret_obj, response_tags)
{
	var htmlListBuffer = '';

	if(ret_obj['trash_list'] == null)
	{
		htmlListBuffer = '<tr>' +
							'<td colspan="3" style="text-align:center;">'+ret_obj['message']+'</td>' +
						'</tr>';
	}
	else
	{
		var trash_list = ret_obj['trash_list']['item'];

		if(!jQuery.isArray(trash_list)) trash_list = [trash_list];
		for(var x in trash_list)
		{
			var objTrash = trash_list[x];
			var remover = objTrash.removerFound && objTrash.nickName ? objTrash.nickName : (Number(objTrash.removerSrl) ? '#' + Number(objTrash.removerSrl) : '-');
			var title = '';
			if(objTrash.title == '') title = no_text_comment;
			else title = objTrash.title;

			htmlListBuffer += '<tr>' +
								'<td class="title">'+ title +'<input type="hidden" name="cart[]" value="'+objTrash.trashSrl+'" /></td>' +
								'<td class="nowr">'+ remover +'</td>' +
								'<td class="nowr">'+ objTrash.ipaddress +'</td>' +
							'</tr>';
		}
		jQuery('#fo_list :submit').prop('disabled', false);
		jQuery('#selectedTrashCount').html(trash_list.length);
	}
	jQuery('#trashManageListTable>tbody').html(htmlListBuffer);
}
