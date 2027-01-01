# BF_TYPE_NOT_PINNED: the save writes whichever type a content type's get_data() sets.
BEGIN {
    $from = q~        $fromform->type = $this->authoritative_type();~;
    $to = q~        // Mutated: the type is not pinned.~;
}
s/\Q$from\E/$to/;
