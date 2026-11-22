# BF_ID_NOT_PINNED: the save writes whichever row a content type's get_data() names.
BEGIN {
    $from = q~        $fromform->id = $this->targetitem !== null ? (int) $this->targetitem->id : 0;~;
    $to = q~        // Mutated: the id is not pinned.~;
}
s/\Q$from\E/$to/;
