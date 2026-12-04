<?php

namespace App\Mpesa;

use RuntimeException;

/**
 * Safaricom may have received the request but its answer never came back (a read timeout, a dropped connection, a
 * gateway timeout). Unlike a refusal, the request may have been acted on: for an M-Pesa prompt, the customer's phone
 * may still show it.
 */
final class NoAnswerFromMpesa extends RuntimeException {}
