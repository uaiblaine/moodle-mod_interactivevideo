# BF_USABLE_TYPE_UNCHECKED: a form that saves on its own writes a type the site may not use.
BEGIN {
    $from = q~        \interactivevideo_util::require_usable_type($this->authoritative_type());~;
    $to = q~        // Mutated: the type is not checked.~;
}
s/\Q$from\E/$to/;
