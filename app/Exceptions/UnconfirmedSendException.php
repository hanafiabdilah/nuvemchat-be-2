<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The channel never said whether it took this send, so it may have gone out.
 *
 * Not a refusal: whoever catches it and tries again must remember that a
 * refusal of the second attempt says nothing about the first.
 */
class UnconfirmedSendException extends RuntimeException {}
