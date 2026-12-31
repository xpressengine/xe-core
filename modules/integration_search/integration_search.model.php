<?php
/* Copyright (C) XEHub <https://www.xehub.io> */
/**
 * The model class of integration module
 *
 * @author XEHub (developers@xpressengine.com)
 */
class integration_searchModel extends module
{
	/**
	 * Initialization
	 *
	 * @return void
	 */
	function init()
	{
	}

	/**
	 * Set the modules to search
	 *
	 * @param object $args Arguments of the list to search
	 * @param string $target exclude or include
	 * @param string|array $module_srls_list
	 * @return void
	 */
	private function _setModules($args, $target, $module_srls_list)
	{
		if(!is_array($module_srls_list)) $module_srls_list = explode(',', $module_srls_list);
		$module_srls_list = array_filter(array_map('intval', $module_srls_list));
		if(!$module_srls_list) return;

		if($target == 'exclude') $args->exclude_module_srl = implode(',', $module_srls_list);
		else $args->module_srl = implode(',', $module_srls_list);
	}

	/**
	 * Get the modules where the visitor cannot read a public document of somebody else.
	 * The search leaves them out, so that the number of results and the pages are right, too.
	 *
	 * @param string $check isReadable, or isListable if the results show only the title
	 * @return array|BaseObject module_srl list with 0 for the documents without a module, or the error
	 */
	private function _getHiddenModules($check = 'isReadable')
	{
		static $modules = null;
		static $hidden = array();

		if(isset($hidden[$check])) return $hidden[$check];

		if($modules === null)
		{
			$module_list = executeQueryArray('module.getMidList', new stdClass(), array('module_srl', 'module', 'site_srl'));
			if(!$module_list->toBool()) return $module_list;

			$args = new stdClass();
			$args->names = array('access', 'list', 'view');
			$grants = executeQueryArray('integration_search.getModuleGrants', $args);
			if(!$grants->toBool()) return $grants;

			$args = new stdClass();
			$args->name = 'consultation';
			$consultations = executeQueryArray('integration_search.getModuleExtraVars', $args);
			if(!$consultations->toBool()) return $consultations;

			// The modules open to everyone by default and without their own settings are the same as the others of the kind on the site
			$modules = $is_open = array();
			if($module_list->data) foreach($module_list->data as $val)
			{
				if(!isset($is_open[$val->module]))
				{
					$grant_info = getModel('module')->getModuleActionXml($val->module)->grant;
					$is_open[$val->module] = (empty($grant_info->list) || $grant_info->list->default == 'guest') && (empty($grant_info->view) || $grant_info->view->default == 'guest');
				}
				$modules[$val->module_srl] = $is_open[$val->module] ? $val->module . '.' . $val->site_srl : $val->module_srl;
			}
			if($grants->data) foreach($grants->data as $val) $modules[$val->module_srl] = $val->module_srl;
			if($consultations->data) foreach($consultations->data as $val) if($val->value == 'Y') $modules[$val->module_srl] = $val->module_srl;
		}

		$oDocument = new documentItem();
		$oDocument->document_srl = -1;
		$oDocument->adds(array('member_srl' => 0, 'status' => 'PUBLIC', 'is_notice' => 'N'));
		$checked = array();
		$hidden[$check] = array(0);
		foreach($modules as $module_srl => $kind)
		{
			if(!isset($checked[$kind]))
			{
				$oDocument->add('module_srl', $module_srl);
				$checked[$kind] = $oDocument->{$check}();
			}
			if(!$checked[$kind]) $hidden[$check][] = $module_srl;
		}
		return $hidden[$check];
	}

	/**
	 * Search documents
	 *
	 * @param string $target choose target. exclude or include for $module_srls_list
	 * @param string $module_srls_list module_srl list to string type. ef - 102842,59392,102038
	 * @param string $search_target Target
	 * @param string $search_keyword Keyword
	 * @param integer $page page of page navigation
	 * @param integer $list_count list count of page navigation
	 *
	 * @return BaseObject output document list
	 */
	function getDocuments($target, $module_srls_list, $search_target, $search_keyword, $page=1, $list_count = 20)
	{
		// A board shows the title to the visitors who can open the list
		$hidden = $this->_getHiddenModules(in_array($search_target, array('title', 'tag')) ? 'isListable' : 'isReadable');
		if(!is_array($hidden)) return $hidden;

		$args = new stdClass();
		$this->_setModules($args, $target, $module_srls_list);
		if(isset($args->exclude_module_srl)) $hidden[] = $args->exclude_module_srl;
		$args->exclude_module_srl = implode(',', $hidden);

		$args->page = $page;
		$args->list_count = $list_count;
		$args->page_count = 10;
		$args->search_target = $search_target;
		$args->search_keyword = $search_keyword;
		$args->sort_index = 'list_order';
		$args->order_type = 'asc';
		$args->statusList = array('PUBLIC');
		// Get a list of documents
		$oDocumentModel = getModel('document');
		$output = $oDocumentModel->getDocumentList($args);
		if(!$output->toBool() || !$output->data) return $output;

		foreach($output->data as $key => $oDocument)
		{
			if($oDocument->isReadable()) continue;
			// The other parts of the page may use the same object. An empty content would be loaded again for the thumbnail
			$output->data[$key] = clone $oDocument;
			$output->data[$key]->adds(array('content' => ' ', 'uploaded_count' => 0));
		}
		return $output;
	}

	/**
	 * Search comment
	 *
	 * @param string $target choose target. exclude or include for $module_srls_list
	 * @param string $module_srls_list module_srl list to string type. ef - 102842,59392,102038
	 * @param string $search_keyword Keyword
	 * @param integer $page page of page navigation
	 * @param integer $list_count list count of page navigation
	 *
	 * @return BaseObject output comment list
	 */
	function getComments($target, $module_srls_list, $search_keyword, $page=1, $list_count = 20)
	{
		$hidden = $this->_getHiddenModules();
		if(!is_array($hidden)) return $hidden;

		$args = new stdClass();
		$this->_setModules($args, $target, $module_srls_list);
		$args->hidden_module_srl = implode(',', $hidden);
		$args->page = $page;
		$args->list_count = $list_count;
		$args->page_count = 10;
		$args->search_keyword = str_replace(' ', '%', $search_keyword);
		// Like the documents, only the public comments of the public documents are searched
		// document_srl is never 0. The query compares it with 0 so that MySQL reads the comments first, not all the documents
		$output = executeQueryArray('integration_search.getCommentList', $args);
		if(!$output->toBool()|| !$output->data) return $output;

		getClass('comment');
		foreach($output->data as $key => $val)
		{
			$oComment = new commentItem();
			$oComment->setAttribute($val);
			$output->data[$key] = $oComment;
		}

		// Load the documents at once. isReadableTarget() looks at the document of each comment.
		$document_srls = array();
		foreach($output->data as $oComment) $document_srls[] = $oComment->get('document_srl');
		getModel('document')->getDocuments(array_unique($document_srls), false, false);

		$oFileModel = getModel('file');
		foreach($output->data as $oComment)
		{
			// The visitors who can read a comment are the ones who can download its files
			if(!$oFileModel->isReadableTarget($oComment->comment_srl)) $oComment->adds(array('content' => Context::getLang('msg_is_secret'), 'uploaded_count' => 0));
		}
		return $output;
	}

	/**
	 * Search trackbacks
	 *
	 * @param string $target choose target. exclude or include for $module_srls_list
	 * @param string $module_srls_list module_srl list to string type. ef - 102842,59392,102038
	 * @param string $search_target Target
	 * @param string $search_keyword Keyword
	 * @param integer $page page of page navigation
	 * @param integer $list_count list count of page navigation
	 *
	 * @return BaseObject output trackback list
	 */
	function getTrackbacks($target, $module_srls_list, $search_target = "title", $search_keyword, $page=1, $list_count = 20)
	{
		$oTrackbackModel = getAdminModel('trackback');
		if(!$oTrackbackModel) return new BaseObject();
		$hidden = $this->_getHiddenModules();
		if(!is_array($hidden)) return $hidden;

		$args = new stdClass();
		$this->_setModules($args, $target, $module_srls_list);
		if(isset($args->exclude_module_srl)) $hidden[] = $args->exclude_module_srl;
		$args->exclude_module_srl = implode(',', $hidden);
		$args->page = $page;
		$args->list_count = $list_count;
		$args->page_count = 10;
		$args->search_target = $search_target;
		$args->search_keyword = $search_keyword;
		$args->sort_index = 'list_order';
		$args->order_type = 'asc';
		// Get a list of documents
		$output = $oTrackbackModel->getTotalTrackbackList($args);
		if(!$output->toBool()|| !$output->data) return $output;
		return $output;
	}

	/**
	 * Search file
	 *
	 * @param string $target choose target. exclude or include for $module_srls_list
	 * @param string $module_srls_list module_srl list to string type. ef - 102842,59392,102038
	 * @param string $search_keyword Keyword
	 * @param integer $page page of page navigation
	 * @param integer $list_count list count of page navigation
	 * @param string $direct_download Y or N
	 *
	 * @return BaseObject output file list
	 */
	function _getFiles($target, $module_srls_list, $search_keyword, $page, $list_count, $direct_download = 'Y')
	{
		$hidden = $this->_getHiddenModules();
		if(!is_array($hidden)) return $hidden;

		$args = new stdClass();
		$this->_setModules($args, $target, $module_srls_list);
		$args->hidden_module_srl = implode(',', $hidden);
		$args->page = $page;
		$args->list_count = $list_count;
		$args->page_count = 10;
		$args->search_keyword = str_replace(' ', '%', $search_keyword);
		$args->direct_download = $direct_download=='Y'?'Y':'N';
		// Like the documents, only the files of the public documents and comments are searched
		$output = executeQueryArray('integration_search.getFileList', $args);
		if(!$output->toBool() || !$output->data) return $output;

		$target_list = array();
		foreach($output->data as $val) $target_list[] = $val->upload_target_srl;
		$oDocumentModel = getModel('document');
		$document_list = $oDocumentModel->getDocuments($target_list);

		$oFileModel = getModel('file');
		$list = array();
		foreach($output->data as $key => $val)
		{
			$obj = new stdClass;
			$obj->target_srl = $val->upload_target_srl;
			if(!$oFileModel->isReadableTarget($val->upload_target_srl, $val->member_srl))
			{
				$obj->filename = Context::getLang('msg_is_secret');
				$obj->download_count = $obj->file_size = 0;
				$obj->download_url = $obj->src = '';
				$obj->type = 'binary';
				$list[] = $obj;
				continue;
			}
			$obj->filename = $val->source_filename;
			$obj->download_count = $val->download_count;
			$val->download_url = $oFileModel->getDownloadUrl($val->file_srl, $val->sid, $val->module_srl);
			if(substr($val->download_url,0,2)=='./') $val->download_url = substr($val->download_url,2);
			$obj->download_url = Context::getRequestUri().$val->download_url;
			$obj->file_size = $val->file_size;
			// Images
			if(preg_match('/\.(jpg|jpeg|gif|png)$/i', $val->source_filename))
			{
				$obj->type = 'image';

				$thumbnail_path = sprintf('files/thumbnails/%s',getNumberingPath($val->file_srl, 3));
				if(!is_dir($thumbnail_path)) FileHandler::makeDir($thumbnail_path);
				$thumbnail_file = sprintf('%s%dx%d.%s.jpg', $thumbnail_path, 120, 120, 'crop');
				$thumbnail_url  = Context::getRequestUri().$thumbnail_file;
				if(!file_exists($thumbnail_file)) FileHandler::createImageFile($val->uploaded_filename, $thumbnail_file, 120, 120, 'jpg', 'crop');
				$obj->src = sprintf('<img src="%s" alt="%s" width="%d" height="%d" />', $thumbnail_url, htmlspecialchars($obj->filename, ENT_COMPAT | ENT_HTML401, 'UTF-8', false), 120, 120);
			}
			else
			{
				$obj->type = 'binary';
				$obj->src = '';
			}

			$list[] = $obj;
		}
		$output->data = $list;

		if($document_list) foreach($document_list as $key => $val)
		{
			foreach($output->data as $k => $v)
			{
				if($v->target_srl== $val->document_srl)
				{
					$output->data[$k]->url = $val->getPermanentUrl();
					$output->data[$k]->regdate = $val->getRegdate("Y-m-d H:i");
					$output->data[$k]->nick_name = $val->getNickName();
				}
			}
		}

		$oCommentModel = getModel('comment');
		$comment_list = $oCommentModel->getComments($target_list);
		if($comment_list) foreach($comment_list as $key => $val)
		{
			foreach($output->data as $k => $v)
			{
				if($v->target_srl== $val->comment_srl)
				{
					$output->data[$k]->url = $val->getPermanentUrl();
					$output->data[$k]->regdate = $val->getRegdate("Y-m-d H:i");
					$output->data[$k]->nick_name = $val->getNickName();
				}
			}
		}

		return $output;
	}

	/**
	 * Search Multimedia. call function _getFiles().
	 *
	 * @param string $target choose target. exclude or include for $module_srls_list
	 * @param string $module_srls_list module_srl list to string type. ef - 102842,59392,102038
	 * @param string $search_keyword Keyword
	 * @param integer $page page of page navigation
	 * @param integer $list_count list count of page navigation
	 *
	 * @return BaseObject
	 */
	function getImages($target, $module_srls_list, $search_keyword, $page=1, $list_count = 20)
	{
		return $this->_getFiles($target, $module_srls_list, $search_keyword, $page, $list_count);
	}

	/**
	 * Search for attachments. call function _getFiles().
	 *
	 * @param string $target choose target. exclude or include for $module_srls_list
	 * @param string $module_srls_list module_srl list to string type. ef - 102842,59392,102038
	 * @param string $search_keyword Keyword
	 * @param integer $page page of page navigation
	 * @param integer $list_count list count of page navigation
	 *
	 * @return BaseObject
	 */
	function getFiles($target, $module_srls_list, $search_keyword, $page=1, $list_count = 20)
	{
		return $this->_getFiles($target, $module_srls_list, $search_keyword, $page, $list_count, 'N');
	}
}
/* End of file integration_search.model.php */
/* Location: ./modules/integration_search/integration_search.model.php */
