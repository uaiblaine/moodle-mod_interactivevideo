# AU65_IMPORTS_SHARE_A_PLACE: every import into an activity unpacks into the same place.
BEGIN {
    $from = q~$unpackedid = file_get_unused_draft_itemid();~;
    $to = q~$unpackedid = (int) $this->get_target_cm()->id;~;
}
s/\Q$from\E/$to/;
