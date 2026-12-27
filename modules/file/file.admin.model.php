<?php
/* Copyright (C) XEHub <https://www.xehub.io> */
/**
 * Admin model class of the file module
 * @author XEHub (developers@xpressengine.com)
 */
class fileAdminModel extends file
{
	/**
	 * Initialization
	 * @return void
	 */
	function init()
	{
	}

	/**
	 * Get all the attachments in order by time descending (for administrators)
	 *
	 * <pre>
	 * Search options:
	 * - s_module_srl:          int[] or int, search module_srl
	 * - exclude_module_srl:    int[] or int, exclude module_srl
	 * - isvalid:               Y or N
	 * - direct_download:       Y or N
	 * - s_filename:            string, like operation
	 * - s_filesize_more:       int, more operation, byte unit
	 * - s_filesize_mega_more:  int, more operation, mega unit
	 * - s_filesize_less:       int, less operation, byte unit
	 * - s_filesize_mega_less:  int, less operation, mega unit
	 * - s_download_count:      int, more operation
	 * - s_regdate:             string(YYYYMMDDHHMMSS), like prefix operation(STRING%)
	 * - s_ipaddress:           string, like prefix operation
	 * - s_user_id:             string
	 * - s_user_name:           string
	 * - s_nick_name:           string
	 * - sort_index:            string. default: files.file_srl
	 * - page :                 int
	 * - list_count:            int. default: 20
	 * - page_count:            int. default: 10
	 *
	 * Result data:
	 * - file_srl
	 * - upload_target_srl
	 * - upload_target_type
	 * - sid
	 * - module_srl
	 * - member_srl
	 * - download_count
	 * - direct_download
	 * - source_filename
	 * - uploaded_filename
	 * - file_size
	 * - comment
	 * - isvaild
	 * - regdate
	 * - ipaddress
	 * 
	 * </pre>
	 *
	 * @param object $obj Search options
	 * @param array $columnList Column list to get from DB
	 * @return BaseObject BaseObject contains query result
	 */
	function getFileList($obj, $columnList = array())
	{
		$args = new stdClass();
		$this->_makeSearchParam($obj, $args);

		// Set valid/invalid state
		if($obj->isvalid == 'Y') $args->isvalid = 'Y';
		elseif($obj->isvalid == 'N') $args->isvalid = 'N';
		// Set multimedia/common file
		if($obj->direct_download == 'Y') $args->direct_download = 'Y';
		elseif($obj->direct_download == 'N') $args->direct_download= 'N';
		// Set variables
		$args->sort_index = $obj->sort_index;
		$args->page = $obj->page?$obj->page:1;
		$args->list_count = $obj->list_count?$obj->list_count:20;
		$args->page_count = $obj->page_count?$obj->page_count:10;
		$args->s_module_srl = $obj->module_srl;
		$args->exclude_module_srl = $obj->exclude_module_srl;
		// Execute the file.getFileList query
		$output = executeQuery('file.getFileList', $args, $columnList);
		// Return if no result or an error occurs
		if(!$output->toBool()||!count($output->data)) return $output;

		$oFileModel = getModel('file');

		foreach($output->data as $key => $file)
		{
			if($_SESSION['file_management'][$file->file_srl]) $file->isCarted = true;
			else $file->isCarted = false;

			$file->download_url = $oFileModel->getDownloadUrl($file->file_srl, $file->sid, $file->module_srl);
			$output->data[$key] = $file;
		}

		return $output;
	}

	/**
	 * Return number of attachments which belongs to a specific document
	 *
	 * <pre>
	 * Result data:
	 * +---------+-------+
	 * | isvalid | count |
	 * +---------+-------+
	 * | Y       | 00    |
	 * +---------+-------+
	 * | N       | 00    |
	 * +---------+-------+
	 * </pre>
	 *
	 * @param object $obj Search options (not used...)
	 * @return array
	 */
	function getFilesCountByGroupValid($obj = '')
	{
		//$this->_makeSearchParam($obj, $args);

		$output = executeQueryArray('file.getFilesCountByGroupValid', $args);
		return $output->data;
	}

	/**
	 * Return number of attachments which belongs to a specific date
	 *
	 * @param string $date Date string
	 * @return int
	 */
	function getFilesCountByDate($date = '')
	{
		if($date) $args->regDate = date('Ymd', strtotime($date));

		$output = executeQuery('file.getFilesCount', $args);
		if(!$output->toBool()) return 0;

		return $output->data->count;
	}

	/**
	 * Make search parameters from object(private)
	 *
	 * @param object $obj Original searach options
	 * @param object $args Result searach options
	 * @return void
	 */
	function _makeSearchParam(&$obj, &$args)
	{
		// Search options
		$search_target = $obj->search_target?$obj->search_target:trim(Context::get('search_target'));
		$search_keyword = $obj->search_keyword?$obj->search_keyword:trim(Context::get('search_keyword'));

		if($search_target && $search_keyword)
		{
			switch($search_target)
			{
				case 'filename' :
					if($search_keyword) $search_keyword = str_replace(' ','%',$search_keyword);
					$args->s_filename = $search_keyword;
					break;
				case 'filesize_more' :
					$args->s_filesize_more = (int)$search_keyword;
					break;
				case 'filesize_mega_more' :
					$args->s_filesize_more = (int)$search_keyword * 1024 * 1024;
					break;
				case 'filesize_less' :
					$args->s_filesize_less = (int)$search_keyword;
					break;
				case 'filesize_mega_less' :
					$args->s_filesize_less = (int)$search_keyword * 1024 * 1024;
					break;
				case 'download_count' :
					$args->s_download_count = (int)$search_keyword;
					break;
				case 'regdate' :
					$args->s_regdate = $search_keyword;
					break;
				case 'ipaddress' :
					$args->s_ipaddress = $search_keyword;
					break;
				case 'user_id' :
					$args->s_user_id = $search_keyword;
					break;
				case 'user_name' :
					$args->s_user_name = $search_keyword;
					break;
				case 'nick_name' :
					$args->s_nick_name = $search_keyword;
					break;
				case 'isvalid' :
					$args->isvalid = $search_keyword;
					break;
			}
		}
	}

	/**
	 * Get the attachments that are saved under a module but belong to posts or comments of other modules
	 *
	 * An upload can be saved under a different module, such as one of the same name in another site.
	 * The post decides the owner. For a comment, it is the post that the comment is on.
	 *
	 * @param int $module_srl
	 * @return BaseObject The list is in 'file_srls'. An error means that the owners are unknown, not that there are none
	 */
	function getFilesOfOtherModules($module_srl)
	{
		$args = new stdClass();
		$args->module_srl = $module_srl;
		$file_srls = array();
		foreach(array('file.getFilesOfOtherModuleDocuments', 'file.getFilesOfOtherModuleComments') as $query)
		{
			$output = DB::getInstance()->executeQuery($query, $args, NULL, 'master');
			if(!$output->toBool()) return new BaseObject(-1, 'msg_file_owner_unknown');
			foreach(is_object($output->data) ? array($output->data) : (array)$output->data as $file) $file_srls[] = $file->file_srl;
		}

		$output = $this->getTrashedFilesOfOtherModules($module_srl);
		if(!$output->toBool()) return new BaseObject(-1, 'msg_file_owner_unknown');
		$file_srls = array_merge($file_srls, $output->get('file_srls'));

		$output = new BaseObject();
		$output->add('file_srls', $file_srls);
		return $output;
	}

	/**
	 * The same for posts and comments in the trash
	 *
	 * They are not in their tables, and the attachments stay under the old module if the post of a trashed comment moves.
	 * They can still be restored to the module of the post.
	 *
	 * @param int $module_srl
	 * @return BaseObject The list is in 'file_srls'
	 */
	private function getTrashedFilesOfOtherModules($module_srl)
	{
		$oDB = DB::getInstance();
		$result = new BaseObject();
		$result->add('file_srls', array());

		// The check before the deletion may not need the trash, but the deletion does, because the posts are gone by then. So tell now if it cannot be read
		$args = new stdClass();
		$args->lastSrl = 0;
		$args->list_count = 1;
		$output = $oDB->executeQuery('trash.getTrashObjects', $args, NULL, 'master');
		if(!$output->toBool()) return $output;

		$args = new stdClass();
		$args->module_srl = $module_srl;
		$output = $oDB->executeQuery('file.getFilesWithoutTarget', $args, NULL, 'master');
		if(!$output->toBool() || !$output->data) return $output->toBool() ? $result : $output;
		$files = is_object($output->data) ? array($output->data) : $output->data;

		// The trash has no index for the original number, so look through it once
		$modules = $parents = array();
		$args = new stdClass();
		$args->lastSrl = 0;
		$args->list_count = 100;
		do
		{
			$output = $oDB->executeQuery('trash.getTrashObjects', $args, NULL, 'master');
			if(!$output->toBool()) return $output;
			$rows = is_object($output->data) ? array($output->data) : (array)$output->data;
			foreach($rows as $row)
			{
				$args->lastSrl = $row->trash_srl;
				$object = unserialize($row->serialized_object);
				if(!$object) continue;
				$object = (object)$object;
				if($row->origin_module === 'comment') $parents[$object->comment_srl] = $object->document_srl;
				elseif(!$row->origin_module || $row->origin_module === 'document') $modules[$object->document_srl] = $object->module_srl;
			}
		}
		while(count($rows) == $args->list_count);

		$documents = array();
		foreach($files as $file)
		{
			$target = $file->upload_target_srl;
			$documents[$file->file_srl] = $file->document_srl ? $file->document_srl : (isset($parents[$target]) ? $parents[$target] : $target);
		}

		// The post of a trashed comment can be in its table, which is newer than a copy in the trash
		foreach(array_chunk(array_unique($documents), 1000) as $document_srls)
		{
			$args = new stdClass();
			$args->document_srls = $document_srls;
			$output = $oDB->executeQuery('document.getDocumentModules', $args, NULL, 'master');
			if(!$output->toBool()) return $output;
			foreach(is_object($output->data) ? array($output->data) : (array)$output->data as $document) $modules[$document->document_srl] = $document->module_srl;
		}

		$file_srls = array();
		foreach($documents as $file_srl => $document_srl)
		{
			if(!empty($modules[$document_srl]) && $modules[$document_srl] != $module_srl) $file_srls[] = $file_srl;
		}
		$result->add('file_srls', $file_srls);
		return $result;
	}
}
/* End of file file.admin.model.php */
/* Location: ./modules/file/file.admin.model.php */
