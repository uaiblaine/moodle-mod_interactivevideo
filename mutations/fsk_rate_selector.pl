# FSK_RATE_SELECTOR: the player puts the speed a player reports into a selector again.
BEGIN {
    $from = q~                    $('.changerate').filter((_, el) => el.getAttribute('data-rate') === rate).find('i').addClass('bi-check');~;
    $to = q~                    $(`.changerate[data-rate="${rate}"]`).find('i').addClass('bi-check');~;
}
s/\Q$from\E/$to/;
