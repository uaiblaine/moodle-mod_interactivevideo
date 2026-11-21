# OVC_empty_list_is_everyone: a viewer in no group gets the whole-activity denominator.
BEGIN {
    $from = q~$this->groupids ? count_enrolled_users($cm->context, '', $this->groupids) : 0~;
    $to = q~count_enrolled_users($cm->context, '', $this->groupids)~;
}
s/\Q$from\E/$to/;
