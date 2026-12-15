<?php
if(!defined('__XE__')) exit;

/**
 * One move/copy operation. A nested commit alone cannot release the source.
 * Re-read the affected rows because a driver may not support rollback or an
 * enclosing operation may have rolled back to a savepoint and then committed.
 */
class XEAttachmentTransfer
{
	private $created = array();
	private $retired = array();
	private $compensate = FALSE;
	private $undo = array();
	private $aliases = array();
	private $completed = FALSE;
	private $documents = array();
	private $categories = array();

	function rememberCategory($module_srl, $category_srl)
	{
		if($this->compensate && $category_srl) $this->categories[$category_srl] = $module_srl;
	}

	function completeMove()
	{
		$this->completed = TRUE;
	}

	// Plain MySQL drivers acknowledge rollback without undoing any rows.
	// Retain only the inverse of each successful core write for this move.
	function beginNonTransactionalMove()
	{
		$this->compensate = TRUE;
	}

	function remember($query, $args)
	{
		if($this->compensate) $this->undo[] = array($query, clone $args);
	}

	function deleteAlias($document_srl)
	{
		if($this->compensate) $this->aliases[] = $document_srl;
		else getController('document')->deleteDocumentAliasByDocument($document_srl);
	}

	function rememberDeletedFile($row)
	{
		if(!$this->compensate) return;
		$original = clone $row;
		$original->is_cover = $row->cover_image;
		$this->remember('file.insertFile', $original);
	}

	function rememberDocument($row)
	{
		if(!$this->compensate) return;
		$identity = new stdClass();
		$identity->module_srl = $row->module_srl;
		$identity->document_srls = $row->document_srl;
		$this->documents[] = $identity;
		$this->remember('document.updateUploadedCount', $row);
	}

	function rememberModule($query)
	{
		if(!$this->compensate) return;
		foreach($this->documents as $row) $this->remember($query, $row);
	}

	/** A failed copy can leave a partial destination even when copy() returns false. */
	static function copyAttachment($source, $target)
	{
		if(file_exists($target)) return FALSE;
		if(@copy($source, $target) && filesize($target) === filesize($source)) return TRUE;
		if(file_exists($target)) FileHandler::removeFile($target);
		return FALSE;
	}

	function created($srl, $path)
	{
		$this->created[$srl] = $path;
	}

	function retired($srl, $path)
	{
		$this->retired[$srl] = $path;
	}

	function finish($committed)
	{
		if($this->compensate && !$this->completed) $committed = FALSE;
		if($this->compensate && !$committed)
		{
			while($step = array_pop($this->undo))
			{
				$result = executeQuery($step[0], $step[1]);
				if(!$result->toBool())
				{
					error_log('XE move compensation failed at '.$step[0]);
					// Keep both copies if restoration cannot be confirmed.
					return;
				}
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

	/** Both document and reply copies go through the installed file controller. */
	function copyFiles($files, $module_srl, $target_srl, &$paths, $moving = FALSE)
	{
		if(!$files || !is_array($files)) return new BaseObject(-1, 'msg_file_not_found');
		$controller = getController('file');
		$defer = $moving && method_exists($controller, 'deleteTransferredFiles') && is_callable(array($controller, 'deleteTransferredFiles'));
		if($moving && !$defer && !is_callable(array($controller, 'deleteFile'))) return new BaseObject(-1, 'fail_to_move');
		$ids = array();
		foreach($files as $file)
		{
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
		if(!$moving) return new BaseObject();

		// Independent storage extensions may only implement deleteFile().
		$result = $defer
			? $controller->deleteTransferredFiles($ids, $this)
			: $controller->deleteFile($ids);
		$result = $this->storageResult($result);
		if(!$result->toBool()) return $result;
		return $this->storageResult($controller->setFilesValid($target_srl));
	}

	/** Legacy controllers may return nothing on success. */
	private function storageResult($result)
	{
		if($result === FALSE) return new BaseObject(-1, 'fail_to_move');
		return is_object($result) && method_exists($result, 'toBool') ? $result : new BaseObject();
	}

	/** Rewrite only links for this attachment, including links in other replies. */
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

	/** Preserve comment file IDs, metadata and binary download URLs. */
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
			$dir = sprintf('./files/attach/%s/%d/%s', $direct ? 'images' : 'binaries', $module_srl, getNumberingPath($id, 3));
			$new = $dir.$random->createSecureSalt(32, 'hex');
			if($direct) $new .= '.'.pathinfo($old, PATHINFO_EXTENSION);
			if(!FileHandler::makeDir($dir) || !self::copyAttachment($old, $new))
			{
				return new BaseObject(-1, 'msg_file_upload_error');
			}
			$this->created($file->file_srl, $new);
			$this->retired($file->file_srl, $old);
			$update = new stdClass;
			$update->file_srl = $file->file_srl;
			$update->module_srl = $module_srl;
			$update->uploaded_filename = $new;
			$result = executeQuery('file.moveCommentAttachment', $update);
			if(!$result->toBool()) return $result;
			$this->remember('file.moveCommentAttachment', $file);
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
