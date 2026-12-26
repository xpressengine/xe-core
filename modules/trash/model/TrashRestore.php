<?php
/* Copyright (C) XEHub <https://www.xehub.io> */

/**
 * Restores an item of the trash step by step
 * Every step is committed on its own, and the item in the trash remembers which triggers are done. The next restore of the item
 * goes on from there and does not call them again. It has to be used outside of any transaction
 * What a trigger has done outside of the database, such as a notice, cannot be taken back. If nobody knows whether a trigger is done, it is left to the administrator
 */
class TrashRestore
{
	/** The beginning of the stored content, which has the token */
	const HEAD_LENGTH = 70;

	/** @var string[] The triggers after the write which come to the same result if they are called again */
	private static $repeatable = array(
		'file.controller.triggerCommentAttachFiles (after)',
		'poll.controller.triggerInsertCommentPoll (after)',
	);

	private $trash_srl;
	/** @var string The content of the item as it is stored now */
	private $stored;
	/** @var array What was moved to the trash */
	private $origin;
	private $token;
	/**
	 * @var array
	 * phase: "before" the write, "write", or "after" it. It is "after" only if the write is committed
	 * now: the trigger which is being called, or "write". done: the finished triggers. unsure: the ones after the write which nobody knows whether they are done
	 * object: what the triggers get
	 */
	private $state = array('phase' => 'before', 'now' => '', 'done' => array(), 'unsure' => array(), 'object' => NULL);
	/** @var string[] What the triggers have returned in this request */
	private $errors = array();

	/**
	 * @param int $trash_srl
	 * @return BaseObject
	 */
	function load($trash_srl)
	{
		$this->trash_srl = $trash_srl;
		$output = $this->_read();
		if(!$output->toBool()) return $output;

		$this->stored = $output->get('stored');
		$content = unserialize($this->stored);
		if(!$content) return new BaseObject(-1, 'fail_restore');

		$this->origin = (array)$content;
		if(isset($this->origin['restore_state']))
		{
			$this->token = $this->origin['restore_token'];
			$this->state = unserialize(base64_decode($this->origin['restore_state']));
			unset($this->origin['restore_token'], $this->origin['restore_state']);
		}
		return new BaseObject();
	}

	/**
	 * Start again, but the triggers whose results are not known are still not called
	 * @return void
	 */
	function reset()
	{
		$this->state = array('phase' => 'before', 'done' => array(), 'object' => NULL) + $this->state;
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
	 * @return string The trigger before the write which was interrupted, or which another request is still calling
	 */
	function getStopped()
	{
		return $this->state['phase'] === 'before' ? $this->state['now'] : '';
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
		$this->state['now'] = '';
		$this->_save();
		return $this->createError($output, $name);
	}

	/**
	 * If the last restore was interrupted in the middle of a step, or another request is still working on it, only tell about it
	 * If the same administrator restores the item again after that, it goes on. A trigger is left out, and the write is checked in the tables
	 * But a trigger before the write can change what is written. Without its result nothing is written, however often the item is restored
	 * @param string $token Calls such a trigger again. The screen of the item gives it to the administrator who has checked the trigger
	 * @return BaseObject
	 */
	function resume($token = '')
	{
		$now = $this->state['now'];
		if(!$now) return new BaseObject();

		if($this->state['phase'] === 'before')
		{
			if($token !== $this->token) return $this->_createUnsureError('msg_restore_stopped', $now);
			// The trigger gets the object as it was. If another request is still calling it, that request cannot go on after callTriggers() has saved the state
			$this->state['now'] = '';
			return new BaseObject();
		}

		$is_repeatable = in_array($now, self::$repeatable);
		if(!isset($_SESSION['trash_restore'][$this->trash_srl]) || $_SESSION['trash_restore'][$this->trash_srl] !== $this->token)
		{
			$_SESSION['trash_restore'][$this->trash_srl] = $this->token;
			return $this->_createUnsureError($now === 'write' || $is_repeatable ? 'msg_restore_unfinished' : 'msg_restore_unsure', $now);
		}

		unset($_SESSION['trash_restore'][$this->trash_srl]);
		if($now !== 'write' && !$is_repeatable) $this->state['unsure'][] = $now;
		$this->state['now'] = '';
		return $this->_save();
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
		$output = $this->_save();
		if(!$output->toBool()) return $output;

		if($this->state['unsure'])
		{
			$output = $this->_createUnsureError('msg_restore_check', implode(', ', $this->state['unsure']));
			if($this->errors) $output->setMessage(implode(' ', $this->errors) . ' ' . $output->getMessage());
			return $output;
		}

		$args = new stdClass();
		$args->trashSrls = array($this->trash_srl);
		$output = executeQuery('trash.deleteTrash', $args);
		return $output->toBool() ? $output : $this->createError(new BaseObject(-1, 'fail_empty'));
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
	 * @return BaseObject
	 */
	private function _save()
	{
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
		$args->storedHead = substr($this->stored, 0, self::HEAD_LENGTH);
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
	 * @return BaseObject It has the stored content
	 */
	private function _read()
	{
		$args = new stdClass();
		$args->trashSrls = array($this->trash_srl);
		$output = DB::getInstance()->executeQuery('trash.getSelectedTrash', $args, NULL, 'master');
		if(!$output->toBool()) return $this->createError($output);

		$row = is_array($output->data) ? reset($output->data) : $output->data;
		if(!$row) return new BaseObject(-1, 'msg_invalid_request');

		$output = new BaseObject();
		$output->add('stored', $row->serialized_object);
		return $output;
	}
}
/* End of file TrashRestore.php */
/* Location: ./modules/trash/model/TrashRestore.php */
