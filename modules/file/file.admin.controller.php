<?php
/* Copyright (C) XEHub <https://www.xehub.io> */
/**
 * admin controller class of the file module
 * @author XEHub (developers@xpressengine.com)
 */
class fileAdminController extends file
{
	/**
	 * Initialization
	 * @return void
	 */
	function init()
	{
	}

	/**
	 * Delete the attachment of a particular module
	 *
	 * @param int $module_srl Sequence of module to delete files
	 * @return BaseObject
	 */
	function deleteModuleFiles($module_srl)
	{
		// Posts and comments that stay in other modules keep their attachments
		$output = getAdminModel('file')->getFilesOfOtherModules($module_srl);
		if(!$output->toBool()) return $output;
		$kept = array_flip($output->get('file_srls'));

		// Get a full list of attachments
		$args = new stdClass();
		$args->module_srl = $module_srl;
		$columnList = array('file_srl', 'uploaded_filename');
		// A delayed replica can still list files of posts that have moved away.
		$output = DB::getInstance()->executeQuery('file.getModuleFiles', $args, $columnList, 'master');
		if(!$output->toBool()) return $output;
		$files = is_object($output->data) ? array($output->data) : (array)$output->data;
		$file_srls = $paths = array();
		foreach($files as $file)
		{
			if(isset($kept[$file->file_srl])) continue;
			if($kept) $file_srls[] = $file->file_srl;
			$paths[] = $file->uploaded_filename;
		}
		// Remove from the DB
		foreach($kept ? array_chunk($file_srls, 1000) : array(NULL) as $chunk)
		{
			$args->file_srls = $chunk;
			$output = executeQuery($kept ? 'file.deleteModuleFilesBySrl' : 'file.deleteModuleFiles', $args);
			if(!$output->toBool()) return $output;
		}
		// A copied module can still use an image in the original module's directory.
		$db = DB::getInstance();
		$cleanup = function($committed) use ($db, $module_srl, $paths)
		{
			if(!$committed) return;
			foreach(array('images', 'binaries') as $type)
			{
				$args = new stdClass();
				$args->path = sprintf('./files/attach/%s/%s/', $type, $module_srl);
				if(!is_dir($args->path)) continue;

				// Moved posts may still refer to this directory.
				$queries = array('file.getFilesCount');
				if($type === 'images')
				{
					$args->excluded_module_srl = $module_srl;
					$queries[] = 'module.getSkinImagePathCount';
					$queries[] = 'module.getMobileSkinImagePathCount';
				}
				foreach($queries as $query)
				{
					$refs = $db->executeQuery($query, $args, NULL, 'master');
					if(!$refs->toBool() || !isset($refs->data->count) || (string)$refs->data->count !== '0') continue 2;
				}
				FileHandler::removeDir($args->path);
			}

			// Remove the other files one by one, unless another attachment uses the same file
			$searches = $rest = $directories = array();
			foreach($paths as $path)
			{
				if(!FileHandler::exists($path)) continue;
				if(preg_match('@^\./files/attach/(?:images|binaries)/' . (int)$module_srl . '/@', $path, $match)) $searches[$match[0]][$path] = $path;
				else $rest[$path] = $path;
			}
			// One search is enough for a directory of this module. The paths have no index
			foreach(array_merge($searches, array_chunk($rest, 1000, TRUE)) as $directory => $chunk)
			{
				$args = new stdClass();
				if(is_string($directory)) $args->path = $directory;
				else $args->uploaded_filename = array_values($chunk);
				$refs = $db->executeQuery('file.getFilePaths', $args, NULL, 'master');
				if(!$refs->toBool()) continue;
				foreach(is_object($refs->data) ? array($refs->data) : (array)$refs->data as $ref) unset($chunk[$ref->uploaded_filename]);
				foreach($chunk as $path)
				{
					FileHandler::removeFile($path);
					$directories[dirname($path)] = TRUE;
				}
			}
			foreach(array_keys($directories) as $directory) FileHandler::removeBlankDir($directory);
		};
		if(!$db->onTransactionEnd($cleanup)) $cleanup(TRUE);

		return $output;
	}

	/**
	 * Delete selected files from the administrator page
	 *
	 * @return BaseObject
	 */
	function procFileAdminDeleteChecked()
	{
		// An error appears if no document is selected
		$cart = Context::get('cart');
		if(!$cart) return $this->stop('msg_file_cart_is_null');
		if(!is_array($cart)) $file_srl_list= explode('|@|', $cart);
		else $file_srl_list = $cart;
		$file_count = count($file_srl_list);
		if(!$file_count) return $this->stop('msg_file_cart_is_null');

		$oFileController = getController('file');
		// Delete the post
		for($i=0;$i<$file_count;$i++)
		{
			$file_srl = trim($file_srl_list[$i]);
			if(!$file_srl) continue;

			$oFileController->deleteFile($file_srl);
		}

		$this->setMessage( sprintf(Context::getLang('msg_checked_file_is_deleted'), $file_count) );

		$returnUrl = Context::get('success_return_url') ? Context::get('success_return_url') : getNotEncodedUrl('', 'module', 'admin', 'act', 'dispFileAdminList');
		$this->setRedirectUrl($returnUrl);
	}

	/**
	 * Add file information
	 *
	 * @return BaseObject
	 */
	function procFileAdminInsertConfig()
	{
		// Get configurations (using module model object)
		$config = new stdClass();
		$config->allowed_filesize = Context::get('allowed_filesize');
		$config->allowed_attach_size = Context::get('allowed_attach_size');
		$config->allowed_filetypes = str_replace(' ', '', Context::get('allowed_filetypes'));
		$config->allow_outlink = Context::get('allow_outlink');
		$config->allow_outlink_format = Context::get('allow_outlink_format');
		$config->allow_outlink_site = Context::get('allow_outlink_site');
		// Create module Controller object
		$oModuleController = getController('module');
		$output = $oModuleController->insertModuleConfig('file',$config);

		$returnUrl = Context::get('success_return_url') ? Context::get('success_return_url') : getNotEncodedUrl('', 'module', 'admin', 'act', 'dispFileAdminConfig');
		return $this->setRedirectUrl($returnUrl, $output);
	}

	/**
	 * Add file information for each module
	 *
	 * @return void
	 */
	function procFileAdminInsertModuleConfig()
	{
		// Get variables
		$module_srl = Context::get('target_module_srl');
		// In order to configure multiple modules at once
		if(preg_match('/^([0-9,]+)$/',$module_srl)) $module_srl = explode(',',$module_srl);
		else $module_srl = array($module_srl);
		if(!getModel('module')->isModuleManager($module_srl)) return new BaseObject(-1, 'msg_not_permitted');

		$download_grant = Context::get('download_grant');

		$file_config = new stdClass;
		$file_config->allow_outlink = Context::get('allow_outlink');
		$file_config->allow_outlink_format = Context::get('allow_outlink_format');
		$file_config->allow_outlink_site = Context::get('allow_outlink_site');
		$file_config->allowed_filesize = Context::get('allowed_filesize');
		$file_config->allowed_attach_size = Context::get('allowed_attach_size');
		$file_config->allowed_filetypes = str_replace(' ', '', Context::get('allowed_filetypes'));

		if(!is_array($download_grant)) $file_config->download_grant = explode('|@|',$download_grant);
		else $file_config->download_grant = $download_grant;

		//관리자가 허용한 첨부파일의 사이즈가 php.ini의 값보다 큰지 확인하기 - by ovclas
		$userFileAllowSize = FileHandler::returnbytes($file_config->allowed_filesize.'M');
		$userAttachAllowSize = FileHandler::returnbytes($file_config->allowed_attach_size.'M');
		$iniPostMaxSize = FileHandler::returnbytes(ini_get('post_max_size'));
		$iniUploadMaxSize = FileHandler::returnbytes(ini_get('upload_max_filesize'));
		$iniMinSzie = min($iniPostMaxSize, $iniUploadMaxSize);

		if($userFileAllowSize > $iniMinSzie || $userAttachAllowSize > $iniMinSzie)
			return new BaseObject(-1, 'input size over than config in php.ini');

		$oModuleController = getController('module');
		for($i=0;$i<count($module_srl);$i++)
		{
			$srl = trim($module_srl[$i]);
			if(!$srl) continue;
			$oModuleController->insertModulePartConfig('file',$srl,$file_config);
		}

		$this->setError(-1);
		$this->setMessage('success_updated', 'info');

		$returnUrl = Context::get('success_return_url') ? Context::get('success_return_url') : getNotEncodedUrl('', 'module', 'admin', 'act', 'dispBoardAdminContent');
		$this->setRedirectUrl($returnUrl);
	}

	/**
	 * Add to SESSION file srl
	 *
	 * @return BaseObject
	 */
	function procFileAdminAddCart()
	{
		$file_srl = (int)Context::get('file_srl');
		//$fileSrlList = array(500, 502);

		$oFileModel = getModel('file');
		$output = $oFileModel->getFile($file_srl);
		//$output = $oFileModel->getFile($fileSrlList);

		if($output->file_srl)
		{
			if($_SESSION['file_management'][$output->file_srl]) unset($_SESSION['file_management'][$output->file_srl]);
			else $_SESSION['file_management'][$output->file_srl] = true;
		}
	}
}
/* End of file file.admin.controller.php */
/* Location: ./modules/file/file.admin.controller.php */
