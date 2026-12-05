-- Minimal Callers-shaped farm for overlay + role tests
local GROO_TOWN = 157006;
local GROO_GRID = 157010;
local GROO_CAVE = 157011;
local CALLER_GOVERNOR = 157099;
local BEAST = 157072;

function GovernorTimer(e)
	eq.set_timer("SpawnCallers", 60000);
	eq.unique_spawn(GROO_TOWN, 0, 0, 1, 2, 3, 0);
end

function TownTrade(e)
	-- real script uses item:GetID(); overlay supplies trades
end

function CaveTrade(e)
	local item_lib = require("items");
	local contract = 28704;
	if ( item_lib.check_turn_in(e.self, e.trade, {item1 = contract}, 0) ) then
		e.other:QuestReward(e.self, 0, 0, 0, 0, 16976, 10000);
		eq.depop();
	end
end

function CaveTimer(e)
	if ( e.timer == "startwave" ) then
		eq.spawn2(BEAST, 0, 0, 1, 2, 3, 0);
		eq.set_timer("startwave", 180000);
	end
end

function event_encounter_load(e)
	eq.register_npc_event("Callers", Event.timer, CALLER_GOVERNOR, GovernorTimer);
	eq.register_npc_event("Callers", Event.trade, GROO_TOWN, TownTrade);
	eq.register_npc_event("Callers", Event.trade, GROO_CAVE, CaveTrade);
	eq.register_npc_event("Callers", Event.timer, GROO_CAVE, CaveTimer);
	eq.register_npc_event("Callers", Event.waypoint_arrive, GROO_GRID, function(e) end);
	eq.register_npc_event("Callers", Event.death, GROO_CAVE, function(e) end);
end
