<?php
/* Copyright (C) XEHub <https://www.xehub.io> */
/**
 * Controller class of the file module
 * @author XEHub (developers@xpressengine.com)
 */
class fileController extends file
{
	/** @var stdClass Local deletes waiting for the outer transaction. */
	private $pendingDeletes;

	// The original is still needed if a later document trigger rejects the move.
	private $transferDeletes = array();

	/** @var array Targets to flush after a non-transactional deleteFiles() loop. */
	private $batchDeletes = array();

	/**
	 * @param int[]|string[] $srls Original file IDs.
	 * @param XEAttachmentTransfer $transfer Tracks files that must survive until the transaction ends.
	 * @return BaseObject
	 */
	function deleteTransferredFiles($srls, $transfer)
	{
		foreach($srls as $srl) $this->transferDeletes[$srl] = $transfer;
		$result = $this->deleteFile($srls);
		foreach($srls as $srl) unset($this->transferDeletes[$srl]);
		return $result;
	}

	/**
	 * Initialization
	 * @return void
	 */
	function init()
	{
	}

	/**
	 * Upload attachments in the editor
	 *
	 * Attach the file to the upload target srl held in the session of editor_sequence.
	 * Create and return the UploadTargetSrl if not exists so that UI can use the value
	 * for sync. A request that names a different target is rejected.
	 *
	 * @return BaseObject|void Error if the requested target is not the one being edited
	 */
	function procFileUpload()
	{
		Context::setRequestMethod('JSON');
		$file_info = Context::get('Filedata');

		// An error appears if not a normally uploaded file
		if(!is_uploaded_file($file_info['tmp_name'])) exit();

		// Basic variables setting
		$oFileModel = getModel('file');
		$editor_sequence = Context::get('editor_sequence');
		$upload_target_srl = intval(Context::get('uploadTargetSrl'));
		if(!$upload_target_srl) $upload_target_srl = intval(Context::get('upload_target_srl'));
		$module_srl = $this->module_srl;
		// Stop if there is neither upload permission nor information
		if(!$_SESSION['upload_info'][$editor_sequence]->enabled) return $this->stop('msg_file_upload_error');
		// The target belongs to the editor session. A request may only repeat it, not choose another one
		$session_target_srl = intval($_SESSION['upload_info'][$editor_sequence]->upload_target_srl);
		if($upload_target_srl && $upload_target_srl !== $session_target_srl) return $this->stop('msg_invalid_request');
		// A login has moved to a new session, which would not know a target made here
		if(!$session_target_srl && isset($_SESSION['session_renewed'])) return $this->stop('msg_file_upload_error');
		$upload_target_srl = $session_target_srl;
		// Create if upload_target_srl is not defined in the session information
		if(!$upload_target_srl) $_SESSION['upload_info'][$editor_sequence]->upload_target_srl = $upload_target_srl = getNextSequence();

		$output = $this->insertFile($file_info, $module_srl, $upload_target_srl);
		Context::setResponseMethod('JSON');
		$this->add('file_srl',$output->get('file_srl'));
		$this->add('file_size',$output->get('file_size'));
		$this->add('direct_download',$output->get('direct_download'));
		$this->add('source_filename',$output->get('source_filename'));
		$this->add('upload_target_srl',$output->get('upload_target_srl'));
		$this->add('download_url',$output->get('uploaded_filename'));

		if($output->get('direct_download') === 'Y')
		{
			$this->add('download_url',$output->get('uploaded_filename'));
		}
		else
		{
			$this->add('download_url',$oFileModel->getDownloadUrl($output->get('file_srl'), $output->get('sid'), $module_srl));
		}

		if($output->error != '0') {
			$this->stop($output->message);
		}
	}

	/**
	 * Iframe upload attachments
	 *
	 * @return BaseObject
	 */
	function procFileIframeUpload()
	{
		// Basic variables setting
		$editor_sequence = Context::get('editor_sequence');
		$callback = Context::get('callback');
		$module_srl = $this->module_srl;
		$upload_target_srl = intval(Context::get('uploadTargetSrl'));
		if(!$upload_target_srl) $upload_target_srl = intval(Context::get('upload_target_srl'));

		$error = '';
		$session_target_srl = 0;
		// Stop if there is neither upload permission nor information
		if(!$_SESSION['upload_info'][$editor_sequence]->enabled) $error = 'msg_file_upload_error';
		else
		{
			// The target belongs to the editor session. A request may only repeat it, not choose another one
			$session_target_srl = intval($_SESSION['upload_info'][$editor_sequence]->upload_target_srl);
			if($upload_target_srl && $upload_target_srl !== $session_target_srl) $error = 'msg_invalid_request';
			// A login has moved to a new session, which would not know a target made here
			elseif(!$session_target_srl && isset($_SESSION['session_renewed'])) $error = 'msg_file_upload_error';
		}
		if($error)
		{
			// Report through the same template as an upload error so that the callback is called
			Context::set('uploaded_fileinfo', new BaseObject(-1, $error));
			Context::set('layout','none');
			$this->setTemplatePath($this->module_path.'tpl');
			$this->setTemplateFile('iframe');
			return;
		}
		$upload_target_srl = $session_target_srl;
		// Create if upload_target_srl is not defined in the session information
		if(!$upload_target_srl) $_SESSION['upload_info'][$editor_sequence]->upload_target_srl = $upload_target_srl = getNextSequence();

		// Delete and then attempt to re-upload if file_srl is requested
		$file_srl = Context::get('file_srl');
		if($file_srl)
		{
			$oFileModel = getModel('file');
			$logged_info = Context::get('logged_info');
			$file_info = $oFileModel->getFile($file_srl);
			$file_grant = $oFileModel->getFileGrant($file_info, $logged_info);
			if($file_info->file_srl == $file_srl && $file_info->upload_target_srl == $upload_target_srl && $file_grant->is_deletable)
			{
				$this->deleteFile($file_info->file_srl);
			}
		}

		$file_info = Context::get('Filedata');
		// An error appears if not a normally uploaded file
		if(is_uploaded_file($file_info['tmp_name'])) {
			$output = $this->insertFile($file_info, $module_srl, $upload_target_srl);
			Context::set('uploaded_fileinfo',$output);
		}

		Context::set('layout','none');

		$this->setTemplatePath($this->module_path.'tpl');
		$this->setTemplateFile('iframe');
	}

	/**
	 * Image resize
	 *
	 * @return BaseObject
	 */
	function procFileImageResize()
	{
		$file_srl = Context::get('file_srl');
		$width = Context::get('width');
		$height = Context::get('height');

		if(!$file_srl || !$width)
		{
			return new BaseObject(-1,'msg_invalid_request');
		}

		$oFileModel = getModel('file');
		$fileInfo = $oFileModel->getFile($file_srl);
		if(!$fileInfo || $fileInfo->direct_download != 'Y')
		{
			return new BaseObject(-1,'msg_invalid_request');
		}

		$source_src = $fileInfo->uploaded_filename;
		$output_src = $source_src . '.resized' . strrchr($source_src,'.');

		if(!$height) $height = $width-1;

		if(FileHandler::createImageFile($source_src,$output_src,$width,$height,'','ratio'))
		{
			$output = new stdClass();
			$output->info = getimagesize($output_src);
			$output->src = $output_src;
		}
		else
		{
			return new BaseObject(-1,'msg_invalid_request');
		}

		$this->add('resized_info',$output);
	}

	/**
	 * Download Attachment
	 *
	 * <pre>
	 * Receive a request directly
	 * file_srl: File sequence
	 * sid : value in DB for comparison, No download if not matched
	 *
	 * This method call trigger 'file.downloadFile'.
	 * before, after.
	 * Trigger object contains:
	 * - download_url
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
	 * - isvalid
	 * - regdate
	 * - ipaddress
	 * </pre>
	 *
	 * return void
	 */
	function procFileDownload()
	{
		$oFileModel = getModel('file');

		if(isset($this->grant->access) && $this->grant->access !== true) return new BaseObject(-1, 'msg_not_permitted');

		$file_srl = Context::get('file_srl');
		$sid = Context::get('sid');
		$logged_info = Context::get('logged_info');
		// Get file information from the DB
		$columnList = array('file_srl', 'sid', 'isvalid', 'source_filename', 'module_srl', 'uploaded_filename', 'file_size', 'member_srl', 'upload_target_srl', 'upload_target_type');
		$file_obj = $oFileModel->getFile($file_srl, $columnList);
		// If the requested file information is incorrect, an error that file cannot be found appears
		if($file_obj->file_srl!=$file_srl || $file_obj->sid!=$sid) return $this->stop('msg_file_not_found');
		// Notify that file download is not allowed when standing-by(Only a top-administrator is permitted)
		if($logged_info->is_admin != 'Y' && $file_obj->isvalid!='Y') return $this->stop('msg_not_permitted_download');
		// File name
		$filename = $file_obj->source_filename;
		$file_module_config = $oFileModel->getFileModuleConfig($file_obj->module_srl);
		// Not allow the file outlink
		if($file_module_config->allow_outlink == 'N')
		{
			// Handles extension to allow outlink
			if($file_module_config->allow_outlink_format)
			{
				$allow_outlink_format_array = array();
				$allow_outlink_format_array = explode(',', $file_module_config->allow_outlink_format);
				if(!is_array($allow_outlink_format_array)) $allow_outlink_format_array[0] = $file_module_config->allow_outlink_format;

				foreach($allow_outlink_format_array as $val)
				{
					$val = trim($val);
					if(preg_match("/\.{$val}$/i", $filename))
					{
						$file_module_config->allow_outlink = 'Y';
						break;
					}
				}
			}
			// Sites that outlink is allowed
			if($file_module_config->allow_outlink != 'Y')
			{
				$referer = parse_url($_SERVER["HTTP_REFERER"]);
				if($referer['host'] != $_SERVER['HTTP_HOST'])
				{
					if($file_module_config->allow_outlink_site)
					{
						$allow_outlink_site_array = array();
						$allow_outlink_site_array = explode("\n", $file_module_config->allow_outlink_site);
						if(!is_array($allow_outlink_site_array)) $allow_outlink_site_array[0] = $file_module_config->allow_outlink_site;

						foreach($allow_outlink_site_array as $val)
						{
							$site = parse_url(trim($val));
							if($site['host'] == $referer['host'])
							{
								$file_module_config->allow_outlink = 'Y';
								break;
							}
						}
					}
				}
				else $file_module_config->allow_outlink = 'Y';
			}
			if($file_module_config->allow_outlink != 'Y') return $this->stop('msg_not_allowed_outlink');
		}

		// The user must be able to read the document, the comment or the page
		if(!$oFileModel->isReadableTarget($file_obj->upload_target_srl, $file_obj->member_srl)) return $this->stop('msg_not_permitted_download');

		// Check if a permission for file download is granted
		$downloadGrantCount = 0;
		if(is_array($file_module_config->download_grant))
		{
			foreach($file_module_config->download_grant AS $value)
				if($value) $downloadGrantCount++;
		}

		if(is_array($file_module_config->download_grant) && $downloadGrantCount>0)
		{
			if(!Context::get('is_logged')) return $this->stop('msg_not_permitted_download');
			$logged_info = Context::get('logged_info');
			if($logged_info->is_admin != 'Y')
			{
				$oModuleModel =& getModel('module');
				$columnList = array('module_srl', 'site_srl');
				$module_info = $oModuleModel->getModuleInfoByModuleSrl($file_obj->module_srl, $columnList);

				// NULL means the site of this request. Do not use it for a module which is gone
				$site_srl = $file_obj->module_srl ? (int)$module_info->site_srl : NULL;
				if(!$oModuleModel->isSiteAdmin($logged_info, $site_srl))
				{
					$oMemberModel =& getModel('member');
					$member_groups = $oMemberModel->getMemberGroups($logged_info->member_srl, $module_info->site_srl);

					$is_permitted = false;
					for($i=0;$i<count($file_module_config->download_grant);$i++)
					{
						$group_srl = $file_module_config->download_grant[$i];
						if($member_groups[$group_srl])
						{
							$is_permitted = true;
							break;
						}
					}
					if(!$is_permitted) return $this->stop('msg_not_permitted_download');
				}
			}
		}
		// Call a trigger (before)
		$output = ModuleHandler::triggerCall('file.downloadFile', 'before', $file_obj);
		if(!$output->toBool()) return $this->stop(($output->message)?$output->message:'msg_not_permitted_download');


		// 다운로드 후 (가상)
		// Increase download_count
		$args = new stdClass();
		$args->file_srl = $file_srl;
		executeQuery('file.updateFileDownloadCount', $args);
		// Call a trigger (after)
		$output = ModuleHandler::triggerCall('file.downloadFile', 'after', $file_obj);

		$random = new Password();
		$file_key = $_SESSION['__XE_FILE_KEY__'][$file_srl] = $random->createSecureSalt(32, 'hex');
		header('Location: '.getNotEncodedUrl('', 'act', 'procFileOutput','file_srl',$file_srl,'file_key',$file_key));
		Context::close();
		exit();

	}

	public function procFileOutput()
	{
		$oFileModel = getModel('file');
		$file_srl = Context::get('file_srl');
		$file_key = Context::get('file_key');
		if(strstr($_SERVER['HTTP_USER_AGENT'], "Android")) $is_android = true;

		if($is_android && $_SESSION['__XE_FILE_KEY_AND__'][$file_srl]) $session_key = '__XE_FILE_KEY_AND__';
		else $session_key = '__XE_FILE_KEY__';
		$columnList = array('source_filename', 'uploaded_filename', 'file_size');
		$file_obj = $oFileModel->getFile($file_srl, $columnList);

		$uploaded_filename = $file_obj->uploaded_filename;

		if(!file_exists($uploaded_filename)) return $this->stop('msg_file_not_found');

		if(!$file_key || $_SESSION[$session_key][$file_srl] != $file_key)
		{
			unset($_SESSION[$session_key][$file_srl]);
			return $this->stop('msg_invalid_request');
		}

		$file_size = $file_obj->file_size;
		$filename = $file_obj->source_filename;
		
		if(preg_match('#(?:Chrome|Edge)/(\d+)\.#', $_SERVER['HTTP_USER_AGENT'], $matches) && $matches[1] >= 11)
		{
			if($is_android && preg_match('#\bwv\b|(?:Version|Browser)/\d+#', $_SERVER['HTTP_USER_AGENT']))
			{
				$filename_param = 'filename="' . $filename . '"';
			}
			else
			{
				$filename_param = sprintf('filename="%s"; filename*=UTF-8\'\'%s', $filename, rawurlencode($filename));
			}
		}
		elseif(preg_match('#(?:Firefox|Safari|Trident)/(\d+)\.#', $_SERVER['HTTP_USER_AGENT'], $matches) && $matches[1] >= 6)
		{
			$filename_param = sprintf('filename="%s"; filename*=UTF-8\'\'%s', $filename, rawurlencode($filename));
		}
		elseif(strpos($_SERVER['HTTP_USER_AGENT'], 'MSIE') !== FALSE)
		{
			$filename = rawurlencode($filename);
			$filename_param = 'filename="' . preg_replace('/\./', '%2e', $filename, substr_count($filename, '.') - 1) . '"';
		}
		else
		{
			$filename_param = 'filename="' . $filename . '"';
		}

		if($is_android)
		{
			if($_SESSION['__XE_FILE_KEY__'][$file_srl]) $_SESSION['__XE_FILE_KEY_AND__'][$file_srl] = $file_key;
		}

		unset($_SESSION[$session_key][$file_srl]);

		Context::close();

		$fp = fopen($uploaded_filename, 'rb');
		if(!$fp) return $this->stop('msg_file_not_found');

		header("Cache-Control: ");
		header("Pragma: ");
		header("Content-Type: application/octet-stream");
		header("Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT");

		header("Content-Length: " .(string)($file_size));
		header('Content-Disposition: attachment; ' . $filename_param);
		header("Content-Transfer-Encoding: binary\n");

		// if file size is lager than 10MB, use fread function (#18675748)
		if($file_size > 1024 * 1024)
		{
			while(!feof($fp)) echo fread($fp, 1024);
			fclose($fp);
		}
		else
		{
			fpassthru($fp);
		}

		exit();
	}

	/**
	 * Delete an attachment from the editor
	 *
	 * @return BaseObject
	 */
	function procFileDelete()
	{
		// Basic variable setting(upload_target_srl and module_srl set)
		$editor_sequence = Context::get('editor_sequence');
		$file_srl = Context::get('file_srl');
		$file_srls = Context::get('file_srls');
		if($file_srls) $file_srl = $file_srls;

		// Let the editor finish the request and keep the selection on rejection.
		if(empty($_SESSION['upload_info'][$editor_sequence]->enabled))
		{
			return new BaseObject(-1, 'msg_invalid_request');
		}

		$upload_target_srl = $_SESSION['upload_info'][$editor_sequence]->upload_target_srl;

		$logged_info = Context::get('logged_info');
		$oFileModel = getModel('file');

		$srls = explode(',',$file_srl);
		if(!count($srls)) return;

		$originals = array();
		for($i=0;$i<count($srls);$i++)
		{
			$srl = (int)$srls[$i];
			if(!$srl) continue;

			$args = new stdClass;
			$args->file_srl = $srl;
			$output = executeQuery('file.getFile', $args);
			if(!$output->toBool()) continue;

			$file_info = $output->data;
			if(!$file_info) continue;
			// Files attached to anything other than what this editor is editing are out of scope
			if($file_info->upload_target_srl != $upload_target_srl) continue;

			$file_grant = $oFileModel->getFileGrant($file_info, $logged_info);

			if(!$file_grant->is_deletable) continue;

			$path = $file_info->uploaded_filename;
			$identity = strpos($path, './files/attach/') === 0 ? self::fileIdentity($path) : NULL;
			$originals[$srl] = array($path, $identity);
		}

		if(!$upload_target_srl || !$originals) return;

		// Submit the verified selection only once. A hook may stop a batch after a DELETE.
		try
		{
			$output = $this->deleteFile(array_keys($originals));
		}
		catch(Exception $e)
		{
			$this->reconcileEditorDelete($upload_target_srl, $originals);
			throw $e;
		}
		catch(Throwable $e)
		{
			$this->reconcileEditorDelete($upload_target_srl, $originals);
			throw $e;
		}
		// Some older file controllers return no object on success.
		if($output === FALSE || (is_object($output) && method_exists($output, 'toBool') && !$output->toBool()))
		{
			return $this->reconcileEditorDelete($upload_target_srl, $originals);
		}
	}

	/**
	 * Reconcile a stopped editor request without repeating any hooks.
	 *
	 * @param int $target Upload target ID.
	 * @param array $originals Selected file IDs mapped to paths and local file identities.
	 * @return BaseObject
	 */
	private function reconcileEditorDelete($target, $originals)
	{
		$db = DB::getInstance();
		$args = new stdClass();
		$args->upload_target_srl = $target;
		$args->sort_index = 'file_srl';
		$output = $db->executeQuery('file.getFiles', $args, array('file_srl', 'uploaded_filename'), 'master');
		if(!$output || !$output->toBool()) return new BaseObject(-1, 'msg_error_occured');

		$rows = is_object($output->data) ? array($output->data) : (array)$output->data;
		$paths = array();
		foreach($rows as $row)
		{
			unset($originals[$row->file_srl]);
			$paths[$row->uploaded_filename] = TRUE;
		}
		if(!$originals) return new BaseObject(-1, 'msg_error_occured');

		$args = new stdClass();
		$args->document_srl = $target;
		$args->uploaded_count = count($rows);
		executeQuery('document.updateUploadedCount', $args);
		documentItem::invalidateAttachmentCache($target);

		// A stopped hook may have attached the same path to a new ID on another target.
		// Check on the writer at removal time, even if an outer transaction delays it.
		$isUnused = function($path) use ($db)
		{
			$args = (object)array('uploaded_filename' => $path);
			$result = $db->executeQuery('file.getFileReferenceCount', $args, NULL, 'master');
			return $result && $result->toBool() && isset($result->data->count) && (string)$result->data->count === '0';
		};

		foreach($originals as $srl => $file)
		{
			list($path, $identity) = $file;
			if(!$identity || isset($paths[$path]) || self::fileIdentity($path) !== $identity) continue;

			// An extension may have moved the row to a different target.
			$check = $db->executeQuery('file.getFile', (object)array('file_srl' => $srl), NULL, 'master');
			if(!$check || !$check->toBool() || $check->data) continue;
			if($db->transaction_started && ($db instanceof DBMysqli_innodb || $db instanceof DBMysql_innodb))
			{
				$this->deferFileRemoval($db, $target, $path, $identity, $isUnused);
			}
			elseif($isUnused($path))
			{
				FileHandler::removeFile($path);
			}
		}

		// Let the editor reload the actual list. An outer transaction may still roll back.
		return new BaseObject();
	}

	/**
	 * @param string $path Local attachment path.
	 * @return array|null Metadata used to protect a replacement at the same path.
	 */
	private static function fileIdentity($path)
	{
		$local = FileHandler::getRealPath($path);
		clearstatcache(TRUE, $local);
		$stat = @stat($local);
		return $stat ? array($stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']) : NULL;
	}

	/**
	 * get file list
	 *
	 * @return BaseObject
	 */
	function procFileGetList()
	{
		if(!Context::get('is_logged')) return new BaseObject(-1,'msg_not_permitted');

		$oModuleModel = getModel('module');

		$logged_info = Context::get('logged_info');
		if($logged_info->is_admin !== 'Y' && !$oModuleModel->isSiteAdmin($logged_info))
		{
			return new BaseObject(-1, 'msg_not_permitted');
		}

		$fileSrls = Context::get('file_srls');
		if($fileSrls) $fileSrlList = explode(',', $fileSrls);

		global $lang;
		if(count($fileSrlList) > 0)
		{
			$oFileModel = getModel('file');
			$fileList = $oFileModel->getFile($fileSrlList);
			if(!is_array($fileList)) $fileList = array($fileList);

			if(is_array($fileList))
			{
				foreach($fileList AS $key=>$value)
				{
					$value->human_file_size = FileHandler::filesize($value->file_size);
					if($value->isvalid=='Y') $value->validName = $lang->is_valid;
					else $value->validName = $lang->is_stand_by;
				}
			}
		}
		else
		{
			$fileList = array();
			$this->setMessage($lang->no_files);
		}

		$this->add('file_list', $fileList);
	}
	/**
	 * A trigger to return numbers of attachments in the upload_target_srl (document_srl)
	 *
	 * @param object $obj Trigger object
	 * @return BaseObject
	 */
	function triggerCheckAttached(&$obj)
	{
		$document_srl = $obj->document_srl;
		if(!$document_srl) return new BaseObject();
		// Get numbers of attachments
		$oFileModel = getModel('file');
		$obj->uploaded_count = $oFileModel->getFilesCount($document_srl);

		return new BaseObject();
	}

	/**
	 * A trigger to link the attachment with the upload_target_srl (document_srl)
	 *
	 * @param object $obj Trigger object
	 * @return BaseObject
	 */
	function triggerAttachFiles(&$obj)
	{
		$document_srl = $obj->document_srl;
		if(!$document_srl) return new BaseObject();

		$output = $this->setFilesValid($document_srl);
		if(!$output->toBool()) return $output;

		return new BaseObject();
	}

	/**
	 * A trigger to delete the attachment in the upload_target_srl (document_srl)
	 *
	 * @param object $obj Trigger object
	 * @return BaseObject
	 */
	function triggerDeleteAttached(&$obj)
	{
		$document_srl = $obj->document_srl;
		if(!$document_srl) return new BaseObject();

		$output = $this->deleteFiles($document_srl);
		return $output;
	}

	/**
	 * A trigger to return numbers of attachments in the upload_target_srl (comment_srl)
	 *
	 * @param object $obj Trigger object
	 * @return BaseObject
	 */
	function triggerCommentCheckAttached(&$obj)
	{
		$comment_srl = $obj->comment_srl;
		if(!$comment_srl) return new BaseObject();
		// Get numbers of attachments
		$oFileModel = getModel('file');
		$obj->uploaded_count = $oFileModel->getFilesCount($comment_srl);

		return new BaseObject();
	}

	/**
	 * A trigger to link the attachment with the upload_target_srl (comment_srl)
	 *
	 * @param object $obj Trigger object
	 * @return BaseObject
	 */
	function triggerCommentAttachFiles(&$obj)
	{
		$comment_srl = $obj->comment_srl;
		$uploaded_count = $obj->uploaded_count;
		if(!$comment_srl || !$uploaded_count) return new BaseObject();

		$output = $this->setFilesValid($comment_srl);
		if(!$output->toBool()) return $output;

		return new BaseObject();
	}

	/**
	 * A trigger to delete the attachment in the upload_target_srl (comment_srl)
	 *
	 * @param object $obj Trigger object
	 * @return BaseObject
	 */
	function triggerCommentDeleteAttached(&$obj)
	{
		$comment_srl = $obj->comment_srl;
		if(!$comment_srl) return new BaseObject();

		if($obj->isMoveToTrash) return new BaseObject();

		$output = $this->deleteFiles($comment_srl);
		return $output;
	}

	/**
	 * A trigger to delete all the attachements when deleting the module
	 *
	 * @param object $obj Trigger object
	 * @return BaseObject
	 */
	function triggerDeleteModuleFiles(&$obj)
	{
		$module_srl = $obj->module_srl;
		if(!$module_srl) return new BaseObject();

		$oFileController = getAdminController('file');
		return $oFileController->deleteModuleFiles($module_srl);
	}

	/**
	 * Upload enabled
	 *
	 * @param int $editor_sequence
	 * @param int $upload_target_srl
	 * @return void
	 */
	function setUploadInfo($editor_sequence, $upload_target_srl=0)
	{
		if(!isset($_SESSION['upload_info'][$editor_sequence]))
		{
			$_SESSION['upload_info'][$editor_sequence] = new stdClass();
		}
		$_SESSION['upload_info'][$editor_sequence]->enabled = true;
		$_SESSION['upload_info'][$editor_sequence]->upload_target_srl = $upload_target_srl;
	}

	/**
	 * Set the attachements of the upload_target_srl to be valid
	 * By changing its state to valid when a document is inserted, it prevents from being considered as a unnecessary file
	 *
	 * @param int $upload_target_srl
	 * @return BaseObject
	 */
	function setFilesValid($upload_target_srl)
	{
		$args = new stdClass();
		$args->upload_target_srl = $upload_target_srl;
		return executeQuery('file.updateFileValid', $args);
	}

	/**
	 * Add an attachement
	 *
	 * <pre>
	 * This method call trigger 'file.insertFile'.
	 *
	 * Before trigger object contains:
	 * - module_srl
	 * - upload_target_srl
	 *
	 * After trigger object contains:
	 * - file_srl
	 * - upload_target_srl
	 * - module_srl
	 * - direct_download
	 * - source_filename
	 * - uploaded_filename
	 * - donwload_count
	 * - file_size
	 * - comment
	 * - member_srl
	 * - sid
	 * </pre>
	 *
	 * @param object $file_info PHP file information array
	 * @param int $module_srl Sequence of module to upload file
	 * @param int $upload_target_srl Sequence of target to upload file
	 * @param int $download_count Initial download count
	 * @param bool $manual_insert If set true, pass validation check
	 * @return BaseObject
	 */
	function insertFile($file_info, $module_srl, $upload_target_srl, $download_count = 0, $manual_insert = false)
	{
		// Call a trigger (before)
		$trigger_obj = new stdClass;
		$trigger_obj->module_srl = $module_srl;
		$trigger_obj->upload_target_srl = $upload_target_srl;
		$output = ModuleHandler::triggerCall('file.insertFile', 'before', $trigger_obj);
		if(!$output->toBool()) return $output;

		// A workaround for Firefox upload bug
		if(preg_match('/^=\?UTF-8\?B\?(.+)\?=$/i', $file_info['name'], $match))
		{
			$file_info['name'] = base64_decode(strtr($match[1], ':', '/'));
		}

		if(!$manual_insert)
		{
			// Get the file configurations
			$logged_info = Context::get('logged_info');
			if($logged_info->is_admin != 'Y')
			{
				$oFileModel = getModel('file');
				$config = $oFileModel->getFileConfig($module_srl);

				// check file type
				if(isset($config->allowed_filetypes) && $config->allowed_filetypes !== '*.*')
				{
					$filetypes = explode(';', $config->allowed_filetypes);
					$ext = array();
					foreach($filetypes as $item) {
						$item = explode('.', $item);
						$ext[] = strtolower($item[1]);
					}
					$uploaded_ext = explode('.', $file_info['name']);
					$uploaded_ext = strtolower(array_pop($uploaded_ext));

					if(!in_array($uploaded_ext, $ext))
					{
						return $this->stop('msg_not_allowed_filetype');
					}
				}

				$allowed_filesize = $config->allowed_filesize * 1024 * 1024;
				$allowed_attach_size = $config->allowed_attach_size * 1024 * 1024;
				// An error appears if file size exceeds a limit
				if($allowed_filesize < filesize($file_info['tmp_name'])) return new BaseObject(-1, 'msg_exceeds_limit_size');
				// Get total file size of all attachements (from DB)
				$size_args = new stdClass;
				$size_args->upload_target_srl = $upload_target_srl;
				$output = executeQuery('file.getAttachedFileSize', $size_args);
				$attached_size = (int)$output->data->attached_size + filesize($file_info['tmp_name']);
				if($attached_size > $allowed_attach_size) return new BaseObject(-1, 'msg_exceeds_limit_size');
			}
		}

		// https://github.com/xpressengine/xe-core/issues/1713
		$file_info['name'] = preg_replace('/\.((ph(p|t|ar)?[0-9]?|p?html?|cgi|pl|exe|(?:a|j)sp|inc).*)$/i', '$0-x',$file_info['name']);
		$file_info['name'] = removeHackTag($file_info['name']);
		$file_info['name'] = str_replace(array('<','>'),array('%3C','%3E'),$file_info['name']);
		$file_info['name'] = str_replace('&amp;', '&', $file_info['name']);

		// Get random number generator
		$random = new Password();

		// Set upload path by checking if the attachement is an image or other kinds of file
		if(preg_match("/\.(jpe?g|gif|png|wm[va]|mpe?g|avi|flv|mp[1-4]|as[fx]|wav|midi?|moo?v|qt|r[am]{1,2}|m4v)$/i", $file_info['name']))
		{
			$path = sprintf("./files/attach/images/%s/%s", $module_srl,getNumberingPath($upload_target_srl,3));

			// special character to '_'
			// change to random file name. because window php bug. window php is not recognize unicode character file name - by cherryfilter
			$ext = substr(strrchr($file_info['name'],'.'),1);
			//$_filename = preg_replace('/[#$&*?+%"\']/', '_', $file_info['name']);
			$_filename = $random->createSecureSalt(32, 'hex').'.'.$ext;
			$filename  = $path.$_filename;
			$idx = 1;
			while(file_exists($filename))
			{
				$filename = $path.preg_replace('/\.([a-z0-9]+)$/i','_'.$idx.'.$1',$_filename);
				$idx++;
			}
			$direct_download = 'Y';
		}
		else
		{
			$path = sprintf("./files/attach/binaries/%s/%s", $module_srl, getNumberingPath($upload_target_srl,3));
			$filename = $path.$random->createSecureSalt(32, 'hex');
			$direct_download = 'N';
		}
		// Create a directory
		if(!FileHandler::makeDir($path)) return new BaseObject(-1,'msg_not_permitted_create');

		// Check uploaded file
		if(!$manual_insert && !checkUploadedFile($file_info['tmp_name'], $file_info['name']))  return new BaseObject(-1,'msg_file_upload_error');

		// Get random number generator
		$random = new Password();
		
		// Move the file
		if($manual_insert)
		{
			require_once _XE_PATH_ . 'modules/file/file.transfer.php';
			if(!XEAttachmentTransfer::copyAttachment($file_info['tmp_name'], $filename))
			{
				$filename = $path.$random->createSecureSalt(32, 'hex').(isset($ext) ? '.'.$ext : '');
				if(!XEAttachmentTransfer::copyAttachment($file_info['tmp_name'], $filename))
				{
					return new BaseObject(-1, 'msg_file_upload_error');
				}
			}
		}
		else
		{
			if(!@move_uploaded_file($file_info['tmp_name'], $filename))
			{
				$filename = $path.$random->createSecureSalt(32, 'hex').'.'.$ext;
				if(!@move_uploaded_file($file_info['tmp_name'], $filename))  return new BaseObject(-1,'msg_file_upload_error');
			}
		}
		// Get member information
		$oMemberModel = getModel('member');
		$member_srl = $oMemberModel->getLoggedMemberSrl();
		// List file information
		$args = new stdClass;
		$args->file_srl = getNextSequence();
		$args->upload_target_srl = $upload_target_srl;
		$args->module_srl = $module_srl;
		$args->direct_download = $direct_download;
		$args->source_filename = $file_info['name'];
		$args->uploaded_filename = $filename;
		$args->download_count = $download_count;
		$args->file_size = @filesize($filename);
		$args->comment = NULL;
		$args->member_srl = $member_srl;
		$args->sid = $random->createSecureSalt(32, 'hex');

		$transfer = $manual_insert && isset($file_info['transfer']) && $file_info['transfer'] instanceof XEAttachmentTransfer
			? $file_info['transfer'] : NULL;
		if($transfer) $transfer->created($args->file_srl, $filename);
		$output = executeQuery('file.insertFile', $args);
		if(!$output->toBool()) return $output;
		if($transfer) $transfer->remember('file.deleteFile', $args);
		// Call a trigger (after)
		$trigger_output = ModuleHandler::triggerCall('file.insertFile', 'after', $args);
		if(!$trigger_output->toBool()) return $trigger_output;

		$_SESSION['__XE_UPLOADING_FILES_INFO__'][$args->file_srl] = true;

		$output->add('file_srl', $args->file_srl);
		$output->add('file_size', $args->file_size);
		$output->add('sid', $args->sid);
		$output->add('direct_download', $args->direct_download);
		$output->add('source_filename', $args->source_filename);
		$output->add('upload_target_srl', $upload_target_srl);
		$output->add('uploaded_filename', $args->uploaded_filename);
		return $output;
	}

	/**
	 * Remove originals only after commit. A rolled-back savepoint contributes no paths.
	 *
	 * @param DB $db
	 * @param int $target Upload target ID.
	 * @param string $path Filename stored in the attachment row.
	 * @param array|null $identity File metadata captured before the delete hooks.
	 * @param callable|null $recheck Check for references outside the original target after a hook failure.
	 * @return void
	 */
	private function deferFileRemoval($db, $target, $path, $identity, $recheck = NULL)
	{
		if(!$identity) return;
		if(!isset($this->pendingDeletes))
		{
			$this->pendingDeletes = (object)array('count' => 0, 'paths' => array(), 'recheck' => array());
		}
		$pending = $this->pendingDeletes;
		$pending->count++;
		$db->onTransactionEnd(function($committed) use ($db, $pending, $target, $path, $identity, $recheck)
		{
			if($committed)
			{
				$pending->paths[$target][$path] = $identity;
				if($recheck) $pending->recheck[$path] = $recheck;
			}
			if(--$pending->count) return;

			$targets = $pending->paths;
			$checks = $pending->recheck;
			$pending->paths = $pending->recheck = array();
			// XE stores each attachment in a target-specific directory. Use the indexed target
			// to check for a replacement row, even when its file_srl has changed.
			foreach($targets as $id => $paths)
			{
				$args = new stdClass;
				$args->upload_target_srl = $id;
				$args->sort_index = "file_srl";
				$result = $db->executeQuery('file.getFiles', $args, array('uploaded_filename'), 'master');
				if(!$result || !$result->toBool()) continue;
				$rows = is_object($result->data) ? array($result->data) : $result->data;
				foreach((array)$rows as $row) unset($paths[$row->uploaded_filename]);

				$directories = array();
				foreach($paths as $filename => $original)
				{
					if(isset($checks[$filename]) && !call_user_func($checks[$filename], $filename)) continue;
					$filename = FileHandler::getRealPath($filename);
					clearstatcache(TRUE, $filename);
					$now = @stat($filename);
					if($now && $original === array($now['dev'], $now['ino'], $now['size'], $now['mtime'], $now['ctime']))
					{
						if(FileHandler::removeFile($filename) && strpos($filename, _XE_PATH_ . 'files/attach/') === 0)
						{
							$directories[dirname($filename)] = TRUE;
						}
					}
				}
				// deleteFiles() tried to remove these directories while the originals still existed.
				foreach(array_keys($directories) as $directory) @rmdir($directory);
			}
		});
	}

	/**
	 * Delete the attachment
	 *
	 * <pre>
	 * This method call trigger 'file.deleteFile'.
	 * Before, after trigger object contains:
	 * - download_url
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
	 * - isvalid
	 * - regdate
	 * - ipaddress
	 * </pre>
	 *
	 * @param int $file_srl Sequence of file to delete
	 * @return BaseObject
	 */
	function deleteFile($file_srl)
	{
		if(!$file_srl) return;

		$srls = (is_array($file_srl)) ? $file_srl : explode(',', $file_srl);
		if(!count($srls)) return;

		$immediate = array();
		try
		{
			$result = $this->deleteAttachmentRows($srls, $immediate);
		}
		catch(Exception $e)
		{
			// PHP 5.3 has no finally. An extension can throw after a row was removed.
			$this->finishImmediateDeletes($immediate);
			throw $e;
		}
		catch(Throwable $e)
		{
			$this->finishImmediateDeletes($immediate);
			throw $e;
		}
		$this->finishImmediateDeletes($immediate);

		return $result;
	}

	/**
	 * @param array $immediate Targets whose rows were deleted outside a transaction.
	 * @return void
	 */
	private function finishImmediateDeletes($immediate)
	{
		foreach($immediate as $target)
		{
			if(isset($this->batchDeletes[$target]))
			{
				$this->batchDeletes[$target] = TRUE;
			}
			else
			{
				documentItem::invalidateAttachmentCache($target);
			}
		}
	}

	/**
	 * Keep the legacy trigger and recount order. Even a partial failure may have removed rows.
	 *
	 * @param array $srls Attachment IDs.
	 * @param array $immediate Deleted targets outside a transaction, keyed by target ID.
	 * @return BaseObject|null
	 */
	private function deleteAttachmentRows($srls, &$immediate)
	{
		$oDocumentController = getController('document');
		$documentSrlList = array();
		$scheduled = array();

		foreach($srls as $srl)
		{
			$srl = (int)$srl;
			if(!$srl) 
			{
				continue;
			}

			$args = new stdClass();
			$args->file_srl = $srl;
			$transfer = isset($this->transferDeletes[$srl]) ? $this->transferDeletes[$srl] : NULL;
			$db = DB::getInstance();
			$defer = !$transfer && $db->transaction_started && ($db instanceof DBMysqli_innodb || $db instanceof DBMysql_innodb);
			$output = $db->executeQuery('file.getFile', $args, NULL, ($transfer || $defer) ? 'master' : NULL);
			if(!$output->toBool() || !$output->data)
			{
				if($transfer) return new BaseObject(-1, 'msg_file_not_found');
				continue;
			}

			$file_info = $output->data;

			$target = (int)$file_info->upload_target_srl;
			if($file_info->upload_target_srl)
			{
				$documentSrlList[] = $file_info->upload_target_srl;
			}

			$source_filename = $output->data->source_filename;
			$uploaded_filename = $output->data->uploaded_filename;
			if(strpos($uploaded_filename, "://") !== FALSE) $defer = FALSE;
			if($defer)
			{
				$identity = self::fileIdentity($uploaded_filename);
			}

			// Call a trigger (before)
			$trigger_obj = $transfer ? clone $file_info : $file_info;
			$output = ModuleHandler::triggerCall('file.deleteFile', 'before', $trigger_obj);
			if(!$output->toBool()) return $output;

			// Remove from the DB
			$output = executeQuery('file.deleteFile', $args);
			if(!$output->toBool()) return $output;
			if($transfer)
			{
				$file_info->is_cover = $file_info->cover_image;
				$transfer->remember('file.insertFile', $file_info);
				$transfer->retired($srl, $uploaded_filename);
			}

			if($target > 0 && !isset($scheduled[$target]))
			{
				if($db->transaction_started)
				{
					// Plain MySQL deletes persist unless a transfer compensates them.
					$permanent = !$transfer && $db instanceof DBMysql
						&& !($db instanceof DBMysql_innodb) && !($db instanceof DBMysqli_innodb);
					documentItem::invalidateAttachmentCache($target, $permanent);
					$scheduled[$target] = TRUE;
				}
				else
				{
					$immediate[$target] = $target;
				}
			}

			// Call a trigger (after)
			$trigger_output = ModuleHandler::triggerCall('file.deleteFile', 'after', $trigger_obj);
			if(!$trigger_output->toBool()) return $trigger_output;

			if($defer) $this->deferFileRemoval($db, $target, $uploaded_filename, $identity);
			elseif(!$transfer) FileHandler::removeFile($uploaded_filename);
		}

		$oDocumentController->updateUploaedCount($documentSrlList);

		return $output;
	}

	/**
	 * Delete all attachments of a particular document
	 *
	 * @param int $upload_target_srl Upload target srl to delete files
	 * @return BaseObject
	 */
	function deleteFiles($upload_target_srl)
	{
		// Get a list of attachements
		$oFileModel = getModel('file');
		$columnList = array('file_srl', 'uploaded_filename', 'module_srl');
		$file_list = $oFileModel->getFiles($upload_target_srl, $columnList);
		// Success returned if no attachement exists
		if(!is_array($file_list)||!count($file_list)) return new BaseObject();

		// Delete the file
		$path = array();
		$file_count = count($file_list);
		$owner = !isset($this->batchDeletes[$upload_target_srl]);
		if($owner)
		{
			$this->batchDeletes[$upload_target_srl] = FALSE;
		}
		try
		{
			for($i=0;$i<$file_count;$i++)
			{
				$this->deleteFile($file_list[$i]->file_srl);

				$uploaded_filename = $file_list[$i]->uploaded_filename;
				$path_info = pathinfo($uploaded_filename);
				if(!in_array($path_info['dirname'], $path))
				{
					$path[] = $path_info['dirname'];
				}
			}

			// Remove from the DB
			$args = new stdClass();
			$args->upload_target_srl = $upload_target_srl;
			$output = executeQuery('file.deleteFiles', $args);
		}
		catch(Exception $e)
		{
			if($owner)
			{
				$this->finishBatchDelete($upload_target_srl);
			}
			throw $e;
		}
		catch(Throwable $e)
		{
			if($owner)
			{
				$this->finishBatchDelete($upload_target_srl);
			}
			throw $e;
		}
		if($owner)
		{
			$this->finishBatchDelete($upload_target_srl);
		}
		if(!$output->toBool()) return $output;
		
		// Remove a file directory of the document
		for($i=0, $c=count($path); $i<$c; $i++)
		{
			FileHandler::removeBlankDir($path[$i]);
		}

		return $output;
	}

	/**
	 * @param int|string $target Upload target of the completed batch.
	 * @return void
	 */
	private function finishBatchDelete($target)
	{
		$changed = $this->batchDeletes[$target];
		unset($this->batchDeletes[$target]);
		if($changed)
		{
			documentItem::invalidateAttachmentCache($target);
		}
	}

	/**
	 * Move an attachement to the other document
	 *
	 * @param int $source_srl Sequence of target to move
	 * @param int $target_module_srl New squence of module
	 * @param int $target_srl New sequence of target
	 * @return void
	 */
	function moveFile($source_srl, $target_module_srl, $target_srl)
	{
		if($source_srl == $target_srl) return;

		$oFileModel = getModel('file');
		$file_list = $oFileModel->getFiles($source_srl);
		if(!$file_list) return;

		$file_count = count($file_list);
 
		for($i=0;$i<$file_count;$i++)
		{
			unset($file_info);
			$file_info = $file_list[$i];
			$old_file = $file_info->uploaded_filename;
			// Determine the file path by checking if the file is an image or other kinds
			if(preg_match("/\.(asf|asf|asx|avi|flv|gif|jpeg|jpg|m4a|m4v|mid|midi|moov|mov|mp1|mp2|mp3|mp4|mpeg|mpg|ogg|png|qt|ra|ram|rm|rmm|wav|webm|webp|wma|wmv)$/i", $file_info->source_filename))
			{
				$path = sprintf("./files/attach/images/%s/%s/", $target_module_srl,$target_srl);
				$new_file = $path.$file_info->source_filename;
			}
			else
			{
				$path = sprintf("./files/attach/binaries/%s/%s/", $target_module_srl, $target_srl);
				$random = new Password();
				$new_file = $path.$random->createSecureSalt(32, 'hex');
			}
			// Pass if a target document to move is same
			if($old_file == $new_file) continue;
			// Create a directory
			FileHandler::makeDir($path);
			// Move the file
			FileHandler::rename($old_file, $new_file);
			// Update DB information
			$args = new stdClass;
			$args->file_srl = $file_info->file_srl;
			$args->uploaded_filename = $new_file;
			$args->module_srl = $file_info->module_srl;
			$args->upload_target_srl = $target_srl;
			executeQuery('file.updateFile', $args);
		}
	}

	public function procFileSetCoverImage()
	{
		$vars = Context::getRequestVars();
		$logged_info = Context::get('logged_info');

		if(!$vars->editor_sequence) return new BaseObject(-1, 'msg_invalid_request');
		if(!$_SESSION['upload_info'][$vars->editor_sequence]->enabled) return new BaseObject(-1, 'msg_not_permitted');

		$upload_target_srl = $_SESSION['upload_info'][$vars->editor_sequence]->upload_target_srl;
		if(!$upload_target_srl) return new BaseObject(-1, 'msg_not_founded');

		$oFileModel = getModel('file');
		$file_info = $oFileModel->getFile($vars->file_srl);

		if(!$file_info || $file_info->upload_target_srl != $upload_target_srl) return new BaseObject(-1, 'msg_not_founded');

		// Same rule as deletion: the uploader, the document author, or a manager of the module
		$file_grant = $oFileModel->getFileGrant($file_info, $logged_info);
		if(!$file_grant->is_deletable) return new BaseObject(-1, 'msg_not_permitted');

		$args =  new stdClass();
		$args->file_srl = $file_info->file_srl;
		$args->upload_target_srl = $upload_target_srl;

		$oDB = &DB::getInstance();
		$oDB->begin();
		
		$args->cover_image = 'N';
		$output = executeQuery('file.updateClearCoverImage', $args);
		if(!$output->toBool())
		{
				$oDB->rollback();
				return $output;
		}

		if($file_info->cover_image != 'Y')
		{

			$args->cover_image = 'Y';
			$output = executeQuery('file.updateCoverImage', $args);
			if(!$output->toBool())
			{
				$oDB->rollback();
				return $output;
			}

		}

		$oDB->commit();

		$this->add('is_cover',$args->cover_image);

		// 썸네일 삭제
		$thumbnail_path = sprintf('files/thumbnails/%s', getNumberingPath($upload_target_srl, 3));
		Filehandler::removeFilesInDir($thumbnail_path);
	}

	/**
	 * Find the attachment where a key is upload_target_srl and then return java script code
	 *
	 * @deprecated
	 * @param int $editor_sequence
	 * @param int $upload_target_srl
	 * @return void
	 */
	function printUploadedFileList($editor_sequence, $upload_target_srl)
	{
		return;
	}

	function triggerCopyModule(&$obj)
	{
		$oModuleModel = getModel('module');
		$fileConfig = $oModuleModel->getModulePartConfig('file', $obj->originModuleSrl);

		$oModuleController = getController('module');
		if(is_array($obj->moduleSrlList))
		{
			foreach($obj->moduleSrlList AS $key=>$moduleSrl)
			{
				$oModuleController->insertModulePartConfig('file', $moduleSrl, $fileConfig);
			}
		}
	}
}
/* End of file file.controller.php */
/* Location: ./modules/file/file.controller.php */

