# The bar is drawn over a player that already has a play control.
s/return \$api::player_shows_play\(\) !== true;/return true;/;
