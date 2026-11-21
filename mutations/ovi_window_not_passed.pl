# OVI_window_not_passed: the cm's trim window is dropped, so every activity reads as untrimmed.
BEGIN {
    $from = q~(object) ['starttime' => $starttime, 'endtime' => $endtime]~;
    $to = q~(object) ['starttime' => 0, 'endtime' => 0]~;
}
s/\Q$from\E/$to/;
