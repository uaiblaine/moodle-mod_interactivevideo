# AU12_UNLINKED_NOT_PASSED: the pass is not told which outcomes lost a link.
BEGIN {
    $from = q~$data['unlinked'] = array_map('intval', $unlinked);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
