<?php

namespace App\Domain\Integrations;

use RuntimeException;

/** Meta or the internet was away. It says nothing about the form, so its leads are asked for until they are in. */
final class MetaAway extends RuntimeException {}
