# FSK_RATE_SELECTOR: the player puts the speed a player reports into a selector again.
BEGIN {
    $from = q~$('.changerate').filter((_, el) => el.getAttribute('data-rate') === rate));~;
    $to = q~$(`.changerate[data-rate="${rate}"]`));~;
}
s/\Q$from\E/$to/;
