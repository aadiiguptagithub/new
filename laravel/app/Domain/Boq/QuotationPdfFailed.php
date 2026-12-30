<?php

namespace App\Domain\Boq;

use RuntimeException;

/** The quotation PDF could not be written by any renderer on this server. */
class QuotationPdfFailed extends RuntimeException {}
