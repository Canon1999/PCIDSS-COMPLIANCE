<?php

namespace App\Services;

interface EvidenceScanner
{
    /** Return clean, blocked or error. Only clean permits release. */
    public function scan(string $bytes): string;
}
