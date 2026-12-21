<?php

namespace App\Services\AiMarketing;

use RuntimeException;

/** Video sudah terkirim ke Gemini tetapi masih diproses. Pekerjaan menunggu, bukan gagal. */
class VideoStillProcessing extends RuntimeException {}
