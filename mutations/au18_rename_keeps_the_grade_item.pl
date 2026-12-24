# AU18_RENAME_KEEPS_THE_GRADE_ITEM: a rename leaves the gradebook with the old name.
BEGIN {
    $from = q~            interactivevideo_grade_item_update($instance);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
