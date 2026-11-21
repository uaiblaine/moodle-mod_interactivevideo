# ECM_BROKEN_BINARY_MEASURED: a binary that exists but cannot run measures, and refuses the file as unreadable.
BEGIN {
    $from = q~        if ($this->probe->usable_here()) {~;
    $to = q~        if ($this->probe->is_available()) {~;
}
s/\Q$from\E/$to/;
