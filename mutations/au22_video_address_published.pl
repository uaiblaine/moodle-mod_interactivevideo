# AU22_VIDEO_ADDRESS_PUBLISHED: the course cache holds the video's address.
BEGIN {
    $from = q~    $result->customdata['displayoptions'] = $interactive->displayoptions;
~;
    $to = q~    $result->customdata['displayoptions'] = $interactive->displayoptions;
    $result->customdata['videourl'] = $interactive->videourl;
~;
}
s/\Q$from\E/$to/;
