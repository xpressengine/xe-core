<?php
/* Copyright (C) XEHub <https://www.xehub.io> */

/**
 * @class  boardAPI
 * @author XEHub (developers@xpressengine.com)
 * @brief  board module View Action에 대한 API 처리
 **/

class boardAPI extends board {

/* do not use dispBoardContent .
	function dispBoardContent(&$oModule) {
	}
*/

	/**
	 * @brief notice list
	 **/
	function dispBoardNoticeList(&$oModule) {
		 $oModule->add('notice_list',$this->arrangeContentList(Context::get('notice_list'), $oModule->grant, $oModule->module_srl, $oModule->consultation));
	}


	/**
	 * @brief content list
	 **/
	function dispBoardContentList(&$oModule) {
		$api_type = Context::get('api_type');
		$document_list = $this->arrangeContentList(Context::get('document_list'), $oModule->grant, $oModule->module_srl, $oModule->consultation);

		if($api_type =='summary')
		{
			$content_cut_size = Context::get('content_cut_size');
			$content_cut_size = $content_cut_size?$content_cut_size:50;
			foreach($document_list as $k=>$v)
			{
				$oDocument = new documentItem();
				$oDocument->setAttribute($v, false);
				// Making a summary marks a public document as accessible in the session.
				if($v->content === '' && !$oDocument->isSecret()) continue;
				$document_list[$k]->content = $oDocument->getSummary($content_cut_size);
				unset($oDocument);
			}
		}

		$oModule->add('document_list',$document_list);
		$oModule->add('page_navigation',Context::get('page_navigation'));
	}


	/**
	 * @brief category list
	 **/
	function dispBoardCategoryList(&$oModule) {
		$oModule->add('category_list',Context::get('category_list'));
	}

	/**
	 * @brief board content view
	 **/
	function dispBoardContentView(&$oModule) {
		$oDocument = Context::get('oDocument');
		$extra_vars = $oDocument->getExtraVars();
		if($oDocument->isGranted())
		{
			$oDocument->add('extra_vars',$this->arrangeExtraVars($extra_vars));
		}
		$oModule->add('oDocument',$this->arrangeContent($oDocument));
	}


	/**
	 * @brief contents file list
	 **/
	function dispBoardContentFileList(&$oModule) {
		$oDocument = Context::get('oDocument');
		if($oDocument && $oDocument->isAccessible() && $oDocument->isReadable($oModule->grant, $oModule->consultation))
		{
			$oModule->add('file_list', $this->arrangeFile(Context::get('file_list')));
		}
		else
		{
			$oModule->add('file_list', array());
		}
	}


	/**
	 * @brief tag list
	 **/
	function dispBoardTagList(&$oModule) {
		$oModule->add('tag_list',Context::get('tag_list'));
	}

	/**
	 * @brief comments list
	 **/
	function dispBoardContentCommentList(&$oModule) {
		$oModule->add('comment_list',$this->arrangeComment(Context::get('comment_list')));
	}

	/**
	 * @param object $grant Grants of the user on the board. If given, only the documents the user can view get their content.
	 * @param int $module_srl The board. An addon can add the documents of other boards to the list.
	 * @param bool $consultation Whether the consultation function of the board limits the user
	 **/
	function arrangeContentList($content_list, $grant = null, $module_srl = 0, $consultation = null) {
		$output = array();
		if(count($content_list)) {
			foreach($content_list as $key => $val) {
				$is_own = $val->get('module_srl') == $module_srl;
				$output[] = $this->arrangeContent($val, !$grant || $val->isReadable($is_own ? $grant : null, $is_own ? $consultation : null));
			}
		}
		return $output;
	}


	function arrangeContent($content, $is_readable = true) {
		$oBoardView = getView('board');
		$output = new stdClass;
		if($content){
			$output = $content->gets('document_srl','category_srl','member_srl','nick_name','title','content','tags','readed_count','voted_count','blamed_count','comment_count','regdate','last_update','extra_vars','status');

			// Match the anonymous author representation used by documentItem.
			if($output->member_srl < 0)
			{
				$output->member_srl = 0;
			}

			if($is_readable)
			{
				$output->content = $content->getContent(false, false, true, false, true);
			}
			else
			{
				$output->content = $content->isSecret() ? Context::getLang('msg_is_secret') : '';
			}

			$t_width  = Context::get('thumbnail_width');
			$t_height = Context::get('thumbnail_height');
			$t_type   = Context::get('thumbnail_type');

			if ($is_readable && $t_width && $t_height && $t_type && $content->thumbnailExists($t_width, $t_height, $t_type)) {
				$output->thumbnail_src = $content->getThumbnail($t_width, $t_height, $t_type);
			}
		}
		return $output;
	}

	function arrangeComment($comment_list) {
		$output = array();
		if(count($comment_list) > 0 ) {
			foreach($comment_list as $key => $val){
				$item = null;
				$item = $val->gets('comment_srl','parent_srl','depth','nick_name','content','is_secret','voted_count','blamed_count','regdate','last_update');

				$item->content = $val->getContent(false, false, false);

				$output[] = $item;
			}
		}
		return $output;
	}


	function arrangeFile($file_list) {
		$output = array();
		if(count($file_list) > 0) {
			foreach($file_list as $key => $val){
				$item = new stdClass;
				$item->download_count = $val->download_count;
				$item->source_filename = $val->source_filename;
				$item->file_size = $val->file_size;
				$item->regdate = $val->regdate;
				$output[] = $item;
			}
		}
		return $output;
	}

	function arrangeExtraVars($list) {
		$output = array();
		if(count($list)) {
			foreach($list as $key => $val){
				$item = new stdClass;
				$item->name = $val->name;
				$item->type = $val->type;
				$item->desc = $val->desc;
				$item->value = $val->value;
				$output[] = $item;
			}
		}
		return $output;
	}
}
