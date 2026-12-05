-- Trade→spawn with GetX (dynamic coords) plus one literal spawn.

function event_trade(e)
	local item_lib = require("items");

	if (item_lib.check_turn_in(e.self, e.trade, {item1 = 8720}, 0)) then
		eq.spawn2(48376, 0, 0, e.self:GetX(), e.self:GetY(), e.self:GetZ(), 0);
		eq.spawn2(99902, 0, 0, 10, 20, 30, 0);
		eq.depop_with_timer();
	end
	item_lib.return_items(e.self, e.other, e.trade);
end
