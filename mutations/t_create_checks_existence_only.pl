# T_create_checks_existence_only: The programmatic create path checks only that the item exists.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (empty($data->contentid) || !self::can_use_content((int) $data->contentid, (int) $data->courseid)) {~;
    $to = q~        if (empty($data->contentid) || !$DB->record_exists('contentbank_content', ['id' => $data->contentid])) {~;
}
s/\Q$from\E/$to/;
