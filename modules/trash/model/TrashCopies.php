<?php
/* Copyright (C) XEHub <https://www.xehub.io> */

/**
 * Finds out if a post or a comment is still needed when one of its copies in the trash is emptied
 * There can be more than one copy, for example if the post was moved to the trash again after a restore had stopped halfway
 * All of them share the comments, the attachments and so on, which have to stay until the last copy is emptied
 */
class TrashCopies
{
	/** @var string[] Which post or comment each item is, by trash_srl. Empty if it is something else */
	private $targets = array();

	/**
	 * Read what is in the trash now, and find out about the items which are not known yet
	 * @return BaseObject
	 */
	function load()
	{
		$oDB = DB::getInstance();
		$output = $oDB->executeQuery('trash.getTrashSrls', new stdClass(), NULL, 'master');
		if(!$output->toBool()) return $output;

		$targets = array();
		$unknown = array();
		foreach(is_object($output->data) ? array($output->data) : (array)$output->data as $row)
		{
			if(isset($this->targets[$row->trash_srl])) $targets[$row->trash_srl] = $this->targets[$row->trash_srl];
			else $unknown[] = $row->trash_srl;
		}
		foreach(array_chunk($unknown, 1000) as $trash_srls)
		{
			$args = new stdClass();
			$args->trashSrls = $trash_srls;
			$output = getModel('trash')->getOrigins($args);
			if(!$output->toBool()) return $output;
			foreach($output->get('origins') as $trash_srl => $origin) $targets[$trash_srl] = $this->_getTarget($origin);
		}
		$this->targets = $targets;
		return new BaseObject();
	}

	/**
	 * Lock the item and its known copies with one query, so that they are emptied one after another
	 * @param int $trash_srl
	 * @return BaseObject
	 */
	function lock($trash_srl)
	{
		$copies = $this->_getCopies($trash_srl);
		if(!$copies) return new BaseObject();

		$copies[] = $trash_srl;
		$args = new stdClass();
		$args->trashSrls = array_values($copies);
		return DB::getInstance()->executeQuery('trash.getSelectedTrash', $args, NULL, 'master_for_update');
	}

	/**
	 * @param int $trash_srl
	 * @param TrashRestore $oItem The item, which this request has taken
	 * @param bool $is_locked TRUE if lock() was called in the same transaction
	 * @return BaseObject It has is_shared if only the item may be removed, but not the data of the post or the comment
	 */
	function check($trash_srl, $oItem, $is_locked)
	{
		$output = new BaseObject();
		$is_written = $oItem->isWritten();
		if($is_written === NULL) return new BaseObject(-1, 'fail_empty');
		if($is_written)
		{
			$output->add('is_shared', TRUE);
			return $output;
		}

		// Look again, because a copy may have come or gone since the last time
		$loaded = $this->load();
		if(!$loaded->toBool()) return new BaseObject(-1, 'fail_empty');
		$copies = $this->_getCopies($trash_srl);
		if(!$is_locked)
		{
			foreach($copies as $key => $copy)
			{
				$oCopy = new TrashRestore();
				$loaded = $oCopy->load($copy);
				if($loaded->get('is_missing')) unset($copies[$key]);
				elseif(!$loaded->toBool()) return new BaseObject(-1, 'fail_empty');
				// If both requests leave the data to the other one, nobody removes it
				elseif($oCopy->isBeingEmptied()) return new BaseObject(-1, 'msg_trash_in_use');
			}
		}
		$output->add('is_shared', (bool)$copies);
		return $output;
	}

	/**
	 * @param int $trash_srl
	 * @return int[]
	 */
	private function _getCopies($trash_srl)
	{
		if(empty($this->targets[$trash_srl])) return array();
		return array_diff(array_keys($this->targets, $this->targets[$trash_srl], TRUE), array($trash_srl));
	}

	/**
	 * @param object $origin See trashModel::getOrigins()
	 * @return string
	 */
	private function _getTarget($origin)
	{
		$srl = $origin->module === 'comment' ? $origin->comment_srl : $origin->document_srl;
		return $srl ? $origin->module . '.' . $srl : '';
	}
}
/* End of file TrashCopies.php */
/* Location: ./modules/trash/model/TrashCopies.php */
