# AU42_RESET_READS_AN_UNTICKED_BOX: a reset reads a box the form left out.
BEGIN {
    $from = q~if (!empty($data->reset_gradebook_grades)) {~;
    $to = q~if ($data->reset_gradebook_grades) {~;
}
s/\Q$from\E/$to/;
