<?php

/*
	Benchy
	phoromatic_component_store_linux.php: the signed Linux component bundle (benchy tree, benchy deb, desktop client) the server holds and offers to paired Linux machines (B1)

	This program is free software; you can redistribute it and/or modify
	it under the terms of the GNU General Public License as published by
	the Free Software Foundation; either version 3 of the License, or
	(at your option) any later version.

	This program is distributed in the hope that it will be useful,
	but WITHOUT ANY WARRANTY; without even the implied warranty of
	MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
	GNU General Public License for more details.

	You should have received a copy of the GNU General Public License
	along with this program. If not, see <http://www.gnu.org/licenses/>.
*/

// The linux-x64 sibling of phoromatic_component_store: the same checks, the same bundle shape, its own folder (<storage>/components-linux-x64/), its own
// sequence, its own list of names. The Windows store is not touched by anything here: its folder, state and routes stay as they were, and an old
// engine that reads the Windows route never sees a Linux index. Only the four things below differ; everything else is inherited.

class phoromatic_component_store_linux extends phoromatic_component_store
{
	const PLATFORM = 'linux-x64';
	const SUBDIR = 'components-linux-x64/';
	const KNOWN = array('benchy', 'benchy-deb', 'client');   // install order

	// Tests only (a class has its own copy so the two stores can be pointed at different folders)
	public static $dir_override = null;

	protected static function audit($action, $actor_type, $actor, $actor_detail, $subject, $detail)
	{
		parent::audit($action, $actor_type, $actor, $actor_detail, $subject, array_merge($detail, array('platform' => static::PLATFORM)));
	}

	public static function import_text($o)
	{
		return preg_replace('/(the) component index/i', '$1 Linux component index', parent::import_text($o), 1);
	}
}

?>
