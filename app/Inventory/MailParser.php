<?php declare(strict_types=1);
/*
 Rqwatch
 Copyright (C) 2026 Giannis Kapetanakis

 This Source Code Form is subject to the terms of the Mozilla Public
 License, v. 2.0. If a copy of the MPL was not distributed with this
 file, You can obtain one at http://mozilla.org/MPL/2.0/.
*/

namespace App\Inventory;

use App\Utils\IntegerParameters;

use LogicException;
use Override;
use PhpMimeMailParser\Parser;

/*
 The mail parser, kept from mailparse's misreading of a Content-Type or
 Content-Disposition parameter that is named with a number (IntegerParameters):
 mailparse reads the mail's structure from a copy in which those names are
 changed, and the headers, bodies and attachments are cut from the mail itself,
 at the places mailparse reports - the copy is as long, byte for byte.

 Only what mailparse itself returns comes from the copy: such a parameter's
 name (x for 1), in a part's own Content-Type or Content-Disposition value.

 A stored mail's file is never written to (setPath()).
*/
final class MailParser extends Parser
{
	// the parameter names changed in the copy of the mail last read
	private int $hidden = 0;

	/**
	 * @param string $data
	 * @return $this
	 */
	#[Override]
	public function setText($data) {
		// an empty text is the vendor's to refuse
		$copy = IntegerParameters::hidden($data, $this->hidden);
		parent::setText($copy);

		// the copy is kept, with the newline a text that ends without one is given: the mail takes its place
		if ($copy !== $data) {
			$this->data = $data . substr($this->data, strlen($data));
		}

		return $this;
	}

	/**
	 * A stored mail is read from its file as before, with two exceptions that
	 * are read as text, as a mail fetched from another node is: one with such
	 * names, and one that does not end with a newline. The vendor adds that
	 * newline to the file itself when it can write to it, and a stored mail
	 * stays as it arrived; as text it is added to the copy in memory.
	 * @param string $path
	 * @return $this
	 */
	#[Override]
	public function setPath($path) {
		// a file that cannot be read is the vendor's to report
		$mail = is_file($path) ? file_get_contents($path) : false;
		if ($mail !== false && (!str_ends_with($mail, "\n") || IntegerParameters::hidden($mail) !== $mail)) {
			return $this->setText($mail);
		}

		$this->hidden = 0;
		parent::setPath($path);

		return $this;
	}

	/**
	 * Not used by Rqwatch, and not guarded
	 * @param resource $stream
	 */
	#[Override]
	public function setStream($stream): never {
		throw new LogicException('MailParser reads a mail with setText() or setPath()');
	}

	// how many Content-Type/Content-Disposition parameter names mailparse was not shown in the mail last read
	public function hiddenParameters(): int {
		return $this->hidden;
	}
}
