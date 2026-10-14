# H2_manage_page_skips_the_helper: manage.php serialises the rows without asking the helper.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $item['items'] = interactivevideo_util::manage_list_items($cm, $items);~;
    $to = q~            $item['items'] = $items;~;
}
s/\Q$from\E/$to/;
