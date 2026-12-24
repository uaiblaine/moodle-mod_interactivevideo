# AU32_NEW_RECORDING_DELETED: the clean-up takes the new recording too.
BEGIN {
    $from = q~$file->get_id() != $stored->get_id() && ~;
    $to = q~~;
}
s/\Q$from\E/$to/;
