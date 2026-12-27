<?php
/* Copyright (C) XEHub <https://www.xehub.io> */

/**
 * Restores an item of the trash step by step
 * Every step is committed on its own, and the item in the trash remembers which triggers are done. The next restore of the item
 * goes on from there and does not call them again. It has to be used outside of any transaction
 * What a trigger has done outside of the database, such as a notice, cannot be taken back. If nobody knows whether a trigger is done, it is left to the administrator
 *
 * Tables without transactions use the same record for a restore at once and for emptying, see take(). Only one of them gets the item
 * As long as that request is working, nobody else can go on with the item. When it has ended, even if it was killed, the next one can
 */
class TrashRestore
{
	/** What a post or a comment in the trash is made of */
	private static $tables = array('trash', 'documents', 'document_extra_vars', 'comments', 'comments_list', 'files');

	/** The beginning of the stored content, which has the token */
	const HEAD_LENGTH = 70;

	/** @var string[] The triggers after the write which come to the same result if they are called again */
	private static $repeatable = array(
		'file.controller.triggerCommentAttachFiles (after)',
		'poll.controller.triggerInsertCommentPoll (after)',
	);

	private $trash_srl;
	/** @var string The module which has moved the item to the trash */
	private $module;
	/** @var string The content of the item as it is stored now */
	private $stored;
	/** @var array What was moved to the trash */
	private $origin;
	private $token;
	/**
	 * @var array
	 * phase: "before" the write, "write", or "after" it. It is "after" only if the write is committed
	 * now: the trigger which is being called, or "write" or "empty". done: the finished triggers. unsure: the ones after the write which nobody knows whether they are done
	 * object: what the triggers get. source: the content as it was stored, if it is not an array
	 * owner: the name which the working request holds, see DB::holdName(). It is empty if the database cannot tell when the request ends. NULL if no request is working on the item
	 * is_restored: all of the triggers have been called, but there is something for the administrator to check
	 * is_emptied: the emptying of the item has begun, so its comments and attachments may be gone. This stays until the item leaves the trash
	 */
	private $state = array('phase' => 'before', 'now' => '', 'done' => array(), 'unsure' => array(), 'object' => NULL);
	/** @var bool TRUE if nobody can tell whether an earlier request has ended */
	private $is_owner_unknown = FALSE;
	/** @var array|null $state as it was before take() has marked the item */
	private $previous;
	/** @var string[] What the triggers have returned in this request */
	private $errors = array();

	/**
	 * @return bool TRUE if an item can be locked, and everything that is done with it can be rolled back
	 */
	static function canLock()
	{
		return DB::getInstance()->supportsRowLock(self::$tables);
	}

	/**
	 * @param int $trash_srl
	 * @param string $type master, or master_for_update to lock the item until the end of the transaction
	 * @return BaseObject
	 */
	function load($trash_srl, $type = 'master')
	{
		$this->trash_srl = $trash_srl;
		$output = $this->_read($type);
		if(!$output->toBool()) return $output;

		$this->module = $output->get('module') ? $output->get('module') : 'document';
		$this->stored = $output->get('stored');
		$content = unserialize($this->stored);
		$this->origin = $content ? (array)$content : array();
		if(isset($this->origin['restore_state']))
		{
			$this->token = $this->origin['restore_token'];
			$this->state = unserialize(base64_decode($this->origin['restore_state']));
			$this->is_owner_unknown = isset($this->state['owner']) && $this->state['owner'] === '';
			unset($this->origin['restore_token'], $this->origin['restore_state']);
		}
		// Another module may have stored something else, which goes back to it as it is
		elseif(!$this->origin || !is_array($content)) $this->state['source'] = $this->stored;
		return new BaseObject();
	}

	/**
	 * @return string The content as it was moved to the trash
	 */
	function getSource()
	{
		return isset($this->state['source']) ? $this->state['source'] : serialize($this->origin);
	}

	/**
	 * Start again, but the triggers whose results are not known are still not called
	 * @return void
	 */
	function reset()
	{
		$this->state = array('phase' => 'before', 'done' => array(), 'object' => NULL, 'is_restored' => FALSE) + $this->state;
	}

	/**
	 * @return object
	 */
	function getOrigin()
	{
		return (object)$this->origin;
	}

	/**
	 * @return string
	 */
	function getPhase()
	{
		return $this->state['phase'];
	}

	/**
	 * @return string The trigger before the write which was interrupted, or which another request is still calling. "empty" if the item was being emptied
	 */
	function getStopped()
	{
		if(!empty($this->state['is_emptied'])) return 'empty';
		return $this->state['phase'] === 'before' ? $this->state['now'] : '';
	}

	/**
	 * Keep the item for one request before it is written or emptied as a whole
	 * If the request is interrupted, the record stays and tells the next one what has begun
	 * A restore which has written the post or the comment can only be finished. Emptying the item would leave its attachments hidden
	 * @param string $phase "write" or "empty"
	 * @param bool $is_locked TRUE if the item is locked and everything can be rolled back. Then no record is needed
	 * @param string $token See resume()
	 * @return BaseObject It has is_resumed if an earlier restore may have written the item
	 */
	function take($phase, $is_locked, $token = '')
	{
		if($phase === 'write')
		{
			$output = $this->resume($token);
			if(!$output->toBool()) return $output;

			$is_resumed = $this->state['phase'] === 'write';
			if(!$is_locked) $output = $this->setPhase('write', $this->state['object']);
			$output->add('is_resumed', $is_resumed);
			return $output;
		}

		if($this->_isInUse()) return $this->_createUnsureError('msg_trash_in_use', '');

		$is_emptying = $this->state['now'] === 'empty';
		// A restore which has written the item is not over until all of its triggers are done
		$is_restoring = !$is_emptying && ($this->state['now'] || ($this->state['phase'] !== 'before' && empty($this->state['is_restored'])));
		if($is_restoring && ($this->is_owner_unknown || $this->isWritten() !== FALSE)) return $this->_createUnsureError('msg_empty_unrestored', '');
		// If the last request was interrupted, only tell about it the first time
		if(($is_emptying || $is_restoring) && !$this->_isAskedAgain('empty'))
		{
			return $this->_createUnsureError($is_emptying ? 'msg_empty_unfinished' : 'msg_empty_restoring', '');
		}
		if($is_locked) return new BaseObject();

		$this->previous = $this->state;
		$this->reset();
		$this->state['now'] = 'empty';
		$this->state['is_emptied'] = TRUE;
		return $this->_save();
	}

	/**
	 * Give the item back as it was before take(), because nothing has been removed
	 * @return void
	 */
	function release()
	{
		$this->state = $this->previous;
		$this->_save(TRUE);
	}

	/**
	 * @return bool TRUE unless it is certain that no other request is emptying the item, or has just done it
	 */
	function isBeingEmptied()
	{
		if($this->state['now'] !== 'empty') return FALSE;
		if($this->is_owner_unknown || $this->_isInUse()) return TRUE;

		// The other request has ended. It was interrupted only if it has left the item as it was
		$output = $this->_read();
		return !$output->toBool() || $output->get('stored') !== $this->stored;
	}

	/**
	 * @return bool TRUE if another request is still working on the item. See also $is_owner_unknown
	 */
	private function _isInUse()
	{
		return !empty($this->state['owner']) && DB::getInstance()->isHeldByOther($this->state['owner']);
	}

	/**
	 * @return bool|null TRUE if the post or the comment is in its table. NULL if the table cannot be read
	 */
	function isWritten()
	{
		$column = $this->module . '_srl';
		if(!in_array($this->module, array('document', 'comment')) || !isset($this->origin[$column])) return FALSE;

		$args = new stdClass();
		$args->{$column} = $this->origin[$column];
		$output = DB::getInstance()->executeQuery($this->module . '.get' . ucfirst($this->module), $args, array($column), 'master');
		return $output->toBool() ? !empty($output->data) : NULL;
	}

	/**
	 * @return string
	 */
	function getToken()
	{
		return $this->token;
	}

	/**
	 * @return object|null The object of the earlier restore, as the finished triggers have left it
	 */
	function getObject()
	{
		$obj = $this->state['object'];
		if($obj && !isset($obj->content)) $obj->content = $this->origin['content'];
		return $obj;
	}

	/**
	 * @param string $phase
	 * @param object $obj
	 * @return BaseObject An error if another request goes on with the item
	 */
	function setPhase($phase, $obj)
	{
		$this->state['phase'] = $phase;
		$this->state['now'] = $phase === 'write' ? 'write' : '';
		$this->state['object'] = $obj;
		return $this->_save();
	}

	/**
	 * Stop at the step which has returned an error. It is done again by the next restore
	 * @param BaseObject $output
	 * @param string $name The trigger which has failed
	 * @return BaseObject
	 */
	function stop($output, $name = '')
	{
		// The request before this one may still be emptying the item
		if(!$this->is_owner_unknown || $this->state['now'] !== 'empty') $this->state['now'] = '';
		$this->_save(TRUE);
		return $this->createError($output, $name);
	}

	/**
	 * If another request is still working on the item, it cannot go on, whatever the token is. If nobody can tell, only what has begun can be finished
	 * If the last restore was interrupted in the middle of a step, only tell about it
	 * If the same administrator restores the item again after that, it goes on. A trigger is left out, and the write is checked in the tables
	 * But a trigger before the write can change what is written. Without its result nothing is written, however often the item is restored
	 * The same goes for an item whose emptying has begun
	 * @param string $token Calls such a trigger again, or restores what is left. The screen of the item gives it to the administrator who has checked it
	 * @return BaseObject
	 */
	function resume($token = '')
	{
		if($this->_isInUse()) return $this->_createUnsureError('msg_trash_in_use', '');

		$now = $this->state['now'];
		if($this->is_owner_unknown && $now === 'empty') return $this->_createUnsureError('msg_empty_unfinished', '');
		if(!empty($this->state['is_emptied']))
		{
			if($token !== $this->token) return $this->_createUnsureError('msg_restore_emptied', '');
			$this->state['now'] = '';
			return new BaseObject();
		}
		if(!$now) return new BaseObject();

		if($this->state['phase'] === 'before')
		{
			if($token !== $this->token) return $this->_createUnsureError('msg_restore_stopped', $now);
			// The trigger gets the object as it was
			$this->state['now'] = '';
			return new BaseObject();
		}

		$is_repeatable = in_array($now, self::$repeatable);
		if(!$this->_isAskedAgain('restore'))
		{
			return $this->_createUnsureError($now === 'write' || $is_repeatable ? 'msg_restore_unfinished' : 'msg_restore_unsure', $now);
		}

		if($now !== 'write' && !$is_repeatable) $this->state['unsure'][] = $now;
		$this->state['now'] = '';
		return $this->_save();
	}

	/**
	 * @param string $action "restore" or "empty". What was told about one of them is no consent to the other
	 * @return bool TRUE if the same administrator has been told about this state of the item
	 */
	private function _isAskedAgain($action)
	{
		$notice = $action . ' ' . $this->token;
		$is_told = isset($_SESSION['trash_restore'][$this->trash_srl]) && $_SESSION['trash_restore'][$this->trash_srl] === $notice;
		if($is_told) unset($_SESSION['trash_restore'][$this->trash_srl]);
		else $_SESSION['trash_restore'][$this->trash_srl] = $notice;
		return $is_told;
	}

	/**
	 * Call the triggers which have not been called yet. The caller has to save the result of the last one with setPhase() or finish()
	 * @param string $trigger_name
	 * @param string $called_position
	 * @param object $obj
	 * @return BaseObject
	 */
	function callTriggers($trigger_name, $called_position, &$obj)
	{
		$triggers = getModel('module')->getTriggers($trigger_name, $called_position);
		foreach($triggers ? $triggers : array() as $trigger)
		{
			$name = $trigger->module . '.' . $trigger->type . '.' . $trigger->called_method . ' (' . $called_position . ')';
			if(in_array($name, $this->state['done']) || in_array($name, $this->state['unsure'])) continue;

			$oModule = getModule($trigger->module, $trigger->type);
			if(!$oModule || !method_exists($oModule, $trigger->called_method)) continue;

			$this->state['now'] = $name;
			// If the trigger returns an error, it gets the object again without its changes
			$this->state['object'] = clone $obj;
			$output = $this->_save();
			if(!$output->toBool()) return $output;

			$output = $this->_call($oModule, $trigger->called_method, $obj);
			// It has left a transaction open, so nobody knows what is stored
			if(!$output) return $this->resume();
			$this->state['now'] = '';
			if($output->toBool())
			{
				$this->state['done'][] = $name;
				$this->state['object'] = $obj;
			}
			// Before the write, an error means that the comment is refused
			elseif($called_position === 'before' || in_array($name, self::$repeatable)) return $this->stop($output, $name);
			// It may have left something which has not been rolled back. Do not call it again, but do the rest
			else
			{
				$this->state['unsure'][] = $name;
				$this->errors[] = $this->_getMessage($output, $name);
				$obj = $this->getObject();
			}
		}
		return new BaseObject();
	}

	/**
	 * @param object $oModule
	 * @param string $method
	 * @param object $obj
	 * @return BaseObject|null
	 */
	private function _call($oModule, $method, &$obj)
	{
		$oDB = DB::getInstance();
		$oDB->begin();
		try
		{
			$output = $oModule->{$method}($obj);
		}
		catch(Exception $e)
		{
			$this->_rollbackAll($oDB);
			throw $e;
		}
		catch(Throwable $e)
		{
			$this->_rollbackAll($oDB);
			throw $e;
		}

		$is_failed = is_object($output) && method_exists($output, 'toBool') && !$output->toBool();
		if($is_failed) $oDB->rollback();
		else $oDB->commit();

		if($oDB->getTransactionLevel())
		{
			$this->_rollbackAll($oDB);
			return NULL;
		}
		return $is_failed ? $output : new BaseObject();
	}

	/**
	 * @param DB $oDB
	 * @return void
	 */
	private function _rollbackAll($oDB)
	{
		while($level = $oDB->getTransactionLevel())
		{
			$oDB->rollback();
			if($oDB->getTransactionLevel() >= $level) break;
		}
	}

	/**
	 * Remove the item from the trash, unless there is something for the administrator to check
	 * @return BaseObject
	 */
	function finish()
	{
		$this->state['is_restored'] = TRUE;
		$output = $this->_save((bool)$this->state['unsure']);
		if(!$output->toBool()) return $output;

		if($this->state['unsure'])
		{
			$output = $this->_createUnsureError('msg_restore_check', implode(', ', $this->state['unsure']));
			if($this->errors) $output->setMessage(implode(' ', $this->errors) . ' ' . $output->getMessage());
			return $output;
		}

		$output = $this->delete();
		return $output->toBool() ? $output : $this->createError(new BaseObject(-1, 'fail_empty'));
	}

	/**
	 * Remove the item from the trash, only if no other request has saved a state since then
	 * @return BaseObject
	 */
	function delete()
	{
		$args = new stdClass();
		$args->trashSrl = $this->trash_srl;
		$args->storedHead = $this->_getHead();
		return executeQuery('trash.deleteTrash', $args);
	}

	/**
	 * @param string $code
	 * @param string $name The triggers to check
	 * @return BaseObject
	 */
	private function _createUnsureError($code, $name)
	{
		$output = new BaseObject(-1, sprintf(Context::getLang($code), $name));
		$output->add('is_unsure', TRUE);
		return $output;
	}

	/**
	 * @param BaseObject $output
	 * @param string $name The trigger which has failed
	 * @return BaseObject The error with what the administrator can do
	 */
	function createError($output, $name = '')
	{
		return new BaseObject(-1, $this->_getMessage($output, $name) . ' ' . Context::getLang('about_restore_again'));
	}

	/**
	 * @param BaseObject $output
	 * @param string $name
	 * @return string The message of the database is not for the screen
	 */
	private function _getMessage($output, $name)
	{
		$message = Context::getLang($output->get('_query') ? 'fail_restore' : $output->getMessage());
		return $name ? $message . ' [' . $name . ']' : $message;
	}

	/**
	 * Save the state, only if no other request has saved one since this one read the item
	 * @param bool $is_over TRUE if this request does not work on the item any more
	 * @return BaseObject
	 */
	private function _save($is_over = FALSE)
	{
		// An unknown request may still be working, whoever goes on with the item
		if($this->is_owner_unknown) $this->state['owner'] = '';
		else $this->state['owner'] = $is_over ? NULL : DB::getInstance()->holdName();
		$this->token = md5(uniqid(mt_rand(), TRUE));
		$state = $this->state;
		// The content can be long. Do not store it twice unless a trigger has changed it
		if($state['object'] && $state['object']->content === $this->origin['content'])
		{
			$state['object'] = clone $state['object'];
			unset($state['object']->content);
		}
		// The screens of the trash read the content as an array. The object can have characters which the table cannot store
		$content = array('restore_token' => $this->token, 'restore_state' => base64_encode(serialize($state))) + $this->origin;

		$args = new stdClass();
		$args->trashSrl = $this->trash_srl;
		$args->storedHead = $this->_getHead();
		$args->serializedObject = $this->stored = serialize($content);
		$output = executeQuery('trash.updateTrash', $args);
		if(!$output->toBool()) return $this->createError($output);

		// The database classes do not tell how many rows have changed
		$output = $this->_read();
		if(!$output->toBool() || strncmp($output->get('stored'), $this->stored, self::HEAD_LENGTH))
		{
			return new BaseObject(-1, 'msg_restore_taken');
		}
		return new BaseObject();
	}

	/**
	 * @return string The beginning of the stored content, up to a character which a search does not take as it is
	 */
	private function _getHead()
	{
		$head = substr($this->stored, 0, self::HEAD_LENGTH);
		return substr($head, 0, strcspn($head, '\\' . implode('', array_map('chr', range(128, 255)))));
	}

	/**
	 * @param string $type
	 * @return BaseObject It has the stored content and the module, or is_missing if the item is not in the trash
	 */
	private function _read($type = 'master')
	{
		$args = new stdClass();
		$args->trashSrls = array($this->trash_srl);
		$output = DB::getInstance()->executeQuery('trash.getSelectedTrash', $args, NULL, $type);
		if(!$output->toBool()) return $this->createError($output);

		$row = is_array($output->data) ? reset($output->data) : $output->data;
		if(!$row)
		{
			$output = new BaseObject(-1, 'msg_invalid_request');
			$output->add('is_missing', TRUE);
			return $output;
		}

		$output = new BaseObject();
		$output->add('stored', $row->serialized_object);
		$output->add('module', $row->origin_module);
		return $output;
	}
}
/* End of file TrashRestore.php */
/* Location: ./modules/trash/model/TrashRestore.php */
