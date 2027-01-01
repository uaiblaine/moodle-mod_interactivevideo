# BF_EMPTY_TYPE_PASSES: a form no enabled content type declares creates an interaction with no type.
BEGIN {
    $from = q~        \interactivevideo_util::require_usable_type($this->authoritative_type());~;
    $to = q~        if ($this->authoritative_type() !== '') {
            \interactivevideo_util::require_usable_type($this->authoritative_type());
        }~;
}
s/\Q$from\E/$to/;
