# SK05_customdata_raw: The course-module cache carries the stored addresses unchecked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    $result->customdata['posterimage'] = \\mod_interactivevideo\\local\\external_url::clean((string) $interactive->posterimage);
    $result->customdata['videourl'] = \\mod_interactivevideo\\local\\external_url::clean($interactive->videourl);
~;
    $to = q~    $result->customdata['posterimage'] = $interactive->posterimage;
    $result->customdata['videourl'] = $interactive->videourl;
~;
}
s/\Q$from\E/$to/;
