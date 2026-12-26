<?php
if(!defined('__XE__')) exit;

/**
 * File lifetime follows the enclosing transaction. Only plain MySQL moves
 * need an undo log because their driver cannot roll back database writes.
 */
class XEAttachmentTransfer
{
	private $created = array();
	private $missing = array();
	private $skipped = array();
	private $retired = array();
	private $undo;
	private $aliases = array();
	private $categories = array();

	function getSkippedDocuments()
	{
		return $this->skipped;
	}

	/**
	 * @param bool $compensate Record undo steps for moves without database rollback.
	 */
	function __construct($compensate = FALSE)
	{
		if($compensate) $this->undo = array();
	}

	/**
	 * @param string $query Query ID to run during compensation.
	 * @param object $args Query arguments cloned before the caller changes them.
	 * @return void
	 */
	function remember($query, $args)
	{
		if(isset($this->undo)) $this->undo[] = array($query, clone $args);
	}

	/**
	 * @param int|string $module_srl
	 * @param int|string $category_srl Category to recount after compensation.
	 * @return void
	 */
	function rememberCategory($module_srl, $category_srl)
	{
		if(isset($this->undo) && $category_srl) $this->categories[$category_srl] = $module_srl;
	}

	/**
	 * @param int|string $document_srl Alias removal waits for commit when compensation is enabled.
	 * @return void
	 */
	function deleteAlias($document_srl)
	{
		if(isset($this->undo)) $this->aliases[] = $document_srl;
		else getController('document')->deleteDocumentAliasByDocument($document_srl);
	}

	/**
	 * A failed copy can leave a partial destination even when copy() returns false.
	 *
	 * @param string $source
	 * @param string $target Must not already exist.
	 * @return bool TRUE if the copy succeeded and file sizes match.
	 */
	static function copyAttachment($source, $target)
	{
		if(file_exists($target)) return FALSE;
		if(@copy($source, $target) && filesize($target) === filesize($source)) return TRUE;
		if(file_exists($target)) FileHandler::removeFile($target);
		return FALSE;
	}

	/**
	 * Nothing is left to lose when an original is already gone, so it must not
	 * block the rest of the batch. An unreadable file is still an error.
	 * Paths outside ./files/ belong to storage extensions.
	 *
	 * @param string $path
	 * @return bool
	 */
	static function isMissing($path)
	{
		if(strpos($path, './files/') !== 0) return FALSE;
		$path = FileHandler::getRealPath($path);
		if(file_exists($path)) return FALSE;
		// file_exists() also fails in a directory that PHP may not enter or behind a broken link.
		for($dir = dirname($path); !is_dir($dir) && !is_link($dir) && $dir !== dirname($dir); $dir = dirname($dir));
		return is_dir($dir) && (DIRECTORY_SEPARATOR === '\\' || is_executable($dir));
	}

	/**
	 * A copy without some of its attachments would look complete, and the plain MySQL
	 * drivers cannot roll back earlier copies. Call this before creating anything.
	 *
	 * @param array $document_srl_list
	 * @param bool $require_documents Refuse a document that does not exist. Empty numbers are always skipped.
	 * @param XEAttachmentTransfer|null $selection Track pre-existing gaps for an interactive copy only.
	 * @return object If attachments cannot be copied, unreadable_srls lists the documents to repair.
	 */
	static function checkOriginals($document_srl_list, $require_documents = FALSE, $selection = NULL)
	{
		$oDocumentModel = getModel('document');
		$unreadable = array();
		foreach($document_srl_list as $document_srl)
		{
			$oDocument = $oDocumentModel->getDocument($document_srl);
			if(!$oDocument->isExists())
			{
				if($require_documents && $document_srl) return new BaseObject(-1, 'msg_invalid_document');
				continue;
			}
			$args = new stdClass();
			$args->document_srl = $oDocument->document_srl;
			$output = executeQueryArray('file.getCommentAttachments', $args);
			// Database errors carry the query and the driver's text.
			if(!$output->toBool()) return new BaseObject(-1, 'msg_error_occured');
			foreach(array_merge((array)$oDocument->getUploadedFiles(), (array)$output->data) as $file)
			{
				// Paths outside ./files/ belong to storage extensions.
				if(strpos($file->uploaded_filename, './files/') !== 0) continue;
				$path = FileHandler::getRealPath($file->uploaded_filename);
				if(is_file($path) && is_readable($path)) continue;
				if($selection && !is_link($path) && self::isMissing($file->uploaded_filename))
				{
					$selection->missing[$file->file_srl] = array($file->uploaded_filename, (int)$oDocument->document_srl);
					continue;
				}
				$unreadable[$oDocument->document_srl] = (int)$oDocument->document_srl;
			}
		}
		if(!$unreadable) return new BaseObject();

		$output = new BaseObject(-1, sprintf(Context::getLang('msg_copy_attachment_unreadable'), implode(', ', $unreadable)));
		$output->add('unreadable_srls', $unreadable);
		return $output;
	}

	/**
	 * @param int|string $srl File ID.
	 * @param string $path New file to clean up if the database does not reference it.
	 * @return void
	 */
	function created($srl, $path)
	{
		$this->created[$srl] = $path;
	}

	/**
	 * @param int|string $srl File ID.
	 * @param string $path Original file eligible for cleanup only after commit.
	 * @return void
	 */
	function retired($srl, $path)
	{
		$this->retired[$srl] = $path;
	}

	/**
	 * @param bool $committed Whether the transfer committed.
	 * @return void
	 */
	function finish($committed)
	{
		if(!$committed && isset($this->undo))
		{
			$restored = array();
			while($step = array_pop($this->undo))
			{
				$result = executeQuery($step[0], $step[1]);
				if(!$result->toBool())
				{
					error_log('XE move compensation failed at '.$step[0]);
					// Keep both copies if restoration cannot be confirmed.
					return;
				}
				if($step[0] === 'file.insertFile' || $step[0] === 'file.deleteFile')
				{
					$restored[$step[1]->upload_target_srl] = TRUE;
				}
			}
			// Rollback callbacks run in reverse order, before MyISAM rows are restored here.
			foreach($restored as $target => $unused)
			{
				documentItem::refreshAttachmentState($target);
			}
			foreach($this->categories as $category_srl => $module_srl)
			{
				getController('document')->updateCategoryCount($module_srl, $category_srl);
			}
		}
		if($committed)
		{
			foreach($this->aliases as $id) getController('document')->deleteDocumentAliasByDocument($id);
		}
		$ids = array_keys($this->created + $this->retired);
		foreach(array_chunk($ids, 200) as $chunk)
		{
			$args = new stdClass;
			$args->file_srl = implode(',', $chunk);
			$result = DB::getInstance()->executeQuery('file.getFile', $args, array('file_srl', 'uploaded_filename'), 'master');
			if(!$result->toBool()) continue;
			$current = array();
			$rows = is_object($result->data) ? array($result->data) : $result->data;
			if($rows)
			{
				foreach($rows as $row) $current[$row->file_srl] = $row->uploaded_filename;
			}
			foreach($chunk as $id)
			{
				if(isset($this->created[$id]) && (!isset($current[$id]) || $current[$id] !== $this->created[$id]))
				{
					FileHandler::removeFile($this->created[$id]);
					if(!isset($current[$id])) unset($_SESSION['__XE_UPLOADING_FILES_INFO__'][$id]);
				}
				if($committed && isset($this->retired[$id]) && (!isset($current[$id]) || $current[$id] !== $this->retired[$id]))
				{
					FileHandler::removeFile($this->retired[$id]);
				}
			}
		}
	}

	/**
	 * Both document and reply copies go through the installed file controller.
	 * A move keeps the record and path of a missing original so that a restored
	 * backup is found again. Only an interactive copy may omit a known gap.
	 *
	 * @param object[] $files Source attachment records.
	 * @param int|string $module_srl Destination module.
	 * @param int|string $target_srl Destination document or comment.
	 * @param array $paths Link replacements accumulated by reference.
	 * @param bool $moving Preserve download counts and retire the originals.
	 * @return object Result supporting toBool().
	 */
	function copyFiles($files, $module_srl, $target_srl, &$paths, $moving = FALSE)
	{
		if(!$files)
		{
			// uploaded_count can outlive its records, but a failed lookup is empty too.
			$db = DB::getInstance();
			return $db->isError() ? $db->getError() : new BaseObject();
		}
		if(!is_array($files)) return new BaseObject(-1, 'msg_file_not_found');
		$controller = getController('file');
		$defer = $moving && method_exists($controller, 'deleteTransferredFiles') && is_callable(array($controller, 'deleteTransferredFiles'));
		if($moving && !$defer && !is_callable(array($controller, 'deleteFile'))) return new BaseObject(-1, 'fail_to_move');
		$ids = array();
		foreach($files as $file)
		{
			// A new failure after preflight must still abort the operation.
			if(!$moving && isset($this->missing[$file->file_srl]))
			{
				list($original, $document_srl) = $this->missing[$file->file_srl];
				clearstatcache();
				if($file->uploaded_filename === $original && !is_link(FileHandler::getRealPath($original)) && self::isMissing($original))
				{
					$this->skipped[$document_srl] = $document_srl;
					continue;
				}
			}
			if($moving && self::isMissing($file->uploaded_filename))
			{
				$result = $this->moveRecord($file, $module_srl, $file->uploaded_filename);
				if(!$result->toBool()) return $result;
				if($file->direct_download != 'Y') $this->mapDownload($paths, $file, $module_srl);
				continue;
			}
			$info = array('transfer' => $this, 'tmp_name' => $file->uploaded_filename, 'name' => $file->source_filename);
			$copy = $controller->insertFile($info, $module_srl, $target_srl, $moving ? $file->download_count : 0, TRUE);
			if(!$copy->toBool()) return $copy;

			if($file->direct_download == 'Y')
			{
				$paths[substr($file->uploaded_filename, 2)] = substr($copy->get('uploaded_filename'), 2);
			}
			else
			{
				$this->mapDownload($paths, $file, $module_srl, $copy);
			}
			if($moving) $ids[] = $file->file_srl;
		}
		if(!$ids) return new BaseObject();

		// Independent storage extensions may only implement deleteFile().
		$result = $defer
			? $controller->deleteTransferredFiles($ids, $this)
			: $controller->deleteFile($ids);
		$result = $this->storageResult($result);
		if(!$result->toBool()) return $result;
		return $this->storageResult($controller->setFilesValid($target_srl));
	}

	/**
	 * Change the module and path of an attachment without replacing its record.
	 *
	 * @param object $file Original attachment.
	 * @param int|string $module_srl Destination module.
	 * @param string $path
	 * @return object Result supporting toBool().
	 */
	private function moveRecord($file, $module_srl, $path)
	{
		$args = new stdClass;
		$args->file_srl = $file->file_srl;
		$args->module_srl = $module_srl;
		$args->uploaded_filename = $path;
		$result = executeQuery('file.moveCommentAttachment', $args);
		if($result->toBool()) $this->remember('file.moveCommentAttachment', $file);
		return $result;
	}

	/**
	 * @param mixed $result Legacy controllers may return nothing on success.
	 * @return object Result supporting toBool(). An explicit FALSE indicates failure.
	 */
	private function storageResult($result)
	{
		if($result === FALSE) return new BaseObject(-1, 'fail_to_move');
		return is_object($result) && method_exists($result, 'toBool') ? $result : new BaseObject();
	}

	/**
	 * Rewrite only links for this attachment, including links in other replies.
	 *
	 * @param array $paths Link replacements accumulated by reference.
	 * @param object $file Original attachment.
	 * @param int|string $module_srl Destination module.
	 * @param BaseObject|null $replacement Insert result, or null to keep the file ID and SID.
	 * @return void
	 */
	private function mapDownload(&$paths, $file, $module_srl, $replacement = NULL)
	{
		$model = getModel('file');
		$id = $replacement ? $replacement->get('file_srl') : $file->file_srl;
		$sid = $replacement ? $replacement->get('sid') : $file->sid;
		$old = $model->getDownloadUrl($file->file_srl, $file->sid, $file->module_srl);
		$new = $model->getDownloadUrl($id, $sid, $module_srl);
		if(!$old || !$new || $old === $new) return;
		$paths[$old] = $new;
		$paths[str_replace('&amp;', '&', $old)] = str_replace('&amp;', '&', $new);
		// Older editors omit module_srl. Match the ID and SID together so
		// a shorter ID cannot rewrite an unrelated attachment or plain text.
		if($replacement && $file->sid)
		{
			foreach(array('&amp;', '&') as $separator)
			{
				$paths['file_srl='.$file->file_srl.$separator.'sid='.$file->sid] = 'file_srl='.$id.$separator.'sid='.$sid;
			}
		}
	}

	/**
	 * Preserve comment file IDs, metadata and binary download URLs.
	 *
	 * @param int|string $document_srl Parent document.
	 * @param int|string $module_srl Destination module.
	 * @param array $paths Shared document and comment link replacements, updated by reference.
	 * @return BaseObject
	 */
	function moveCommentFiles($document_srl, $module_srl, &$paths)
	{
		$db = DB::getInstance();
		$args = new stdClass;
		$args->document_srl = $document_srl;
		// Take comment locks before file locks, as the comment editor does.
		$result = $db->executeQuery('comment.getAllComments', $args, array('comment_srl'), 'master_for_update');
		if(!$result->toBool() || !$result->data) return $result;
		$comments = is_array($result->data) ? $result->data : array($result->data);
		$ids = array();
		foreach($comments as $row) $ids[] = $row->comment_srl;
		unset($comments);
		$result = $db->executeQuery('file.getCommentAttachments', $args, NULL, 'master_for_update');
		if(!$result->toBool()) return $result;
		$files = $result->data ? (is_array($result->data) ? $result->data : array($result->data)) : array();
		$random = new Password();
		foreach($files as $file)
		{
			$id = $file->upload_target_srl;
			$old = $file->uploaded_filename;
			$direct = $file->direct_download === 'Y';
			if(self::isMissing($old))
			{
				$result = $this->moveRecord($file, $module_srl, $old);
				if(!$result->toBool()) return $result;
				if(!$direct) $this->mapDownload($paths, $file, $module_srl);
				continue;
			}
			$dir = sprintf('./files/attach/%s/%d/%s', $direct ? 'images' : 'binaries', $module_srl, getNumberingPath($id, 3));
			$new = $dir.$random->createSecureSalt(32, 'hex');
			if($direct) $new .= '.'.pathinfo($old, PATHINFO_EXTENSION);
			if(!FileHandler::makeDir($dir) || !self::copyAttachment($old, $new))
			{
				return new BaseObject(-1, 'msg_file_upload_error');
			}
			$this->created($file->file_srl, $new);
			$this->retired($file->file_srl, $old);
			$result = $this->moveRecord($file, $module_srl, $new);
			if(!$result->toBool()) return $result;
			if($direct) $paths[substr($old, 2)] = substr($new, 2);
			else $this->mapDownload($paths, $file, $module_srl);
		}

		if(!$paths) return new BaseObject();
		// A post and its replies may share inline images. Read current text in
		// bounded batches, and only update comments that reference moved files.
		foreach(array_chunk($ids, 100) as $chunk)
		{
			$args = new stdClass;
			$args->comment_srls = implode(',', $chunk);
			$result = $db->executeQuery('comment.getComments', $args, array('comment_srl', 'content'), 'master_for_update');
			if(!$result->toBool()) return $result;
			if(!$result->data) return new BaseObject(-1, 'msg_invalid_comment');
			$rows = is_array($result->data) ? $result->data : array($result->data);
			if(count($rows) != count($chunk)) return new BaseObject(-1, 'msg_invalid_comment');
			foreach($rows as $row)
			{
				$content = strtr($row->content, $paths);
				if($content === $row->content) continue;
				$original = clone $row;
				$row->content = $content;
				$result = executeQuery('comment.updateAttachmentLinks', $row);
				if(!$result->toBool()) return $result;
				$this->remember('comment.updateAttachmentLinks', $original);
			}
		}
		return new BaseObject();
	}
}
