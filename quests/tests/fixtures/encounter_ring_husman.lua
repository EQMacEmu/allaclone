-- Minimal Husman-shaped ring for encounter extractor tests
local GOVERNOR_TYPE = 167608;
local TOWN_CAT_TYPE = 167203;
local WALKING_CAT_TYPE = 167034;
local ROOTED_CAT_TYPE = 167679;
local FLAG_ID = 68;
local OFFICER_TYPE = 167031;
local FIGHTR_TYPE = 167030;
local MANACRAFTER_TYPE = 167027;
local GRIMLING_TYPES = { OFFICER_TYPE, FIGHTR_TYPE, MANACRAFTER_TYPE };

local SPAWNS = {
	{
		x = -172, y = -1368, z = 29.8,
		types = { FIGHTR_TYPE, MANACRAFTER_TYPE },
		grid = 21
	},
	{
		x = 97, y = -1379, z = 35,
		types = { FIGHTR_TYPE, OFFICER_TYPE },
		grid = 20
	},
};

function SignalEvent(e)
	if ( e.signal == 1 ) then
		eq.spawn2(ROOTED_CAT_TYPE, 0, 0, 1, 2, 3, 0);
		eq.depop_all(WALKING_CAT_TYPE);
		eq.set_timer("start", 30000);
		eq.spawn_condition("grimling", 1, 0);
	elseif ( e.signal == 2 ) then
		eq.stop_timer("wave");
		eq.spawn_condition("grimling", 1, 1);
	end
end

function TimerEvent(e)
	if ( e.timer == "wave" ) then
		SpawnWave();
	elseif ( e.timer == "start" ) then
		eq.stop_timer("start");
		SpawnWave();
		eq.set_timer("wave", 100000);
	end
end

function SpawnWave()
	local spawnType = SPAWNS[1].types[1];
	eq.spawn2(spawnType, 21, 0, -172, -1368, 29.8, 0);
end

function HusmanDeath(e)
	eq.signal(GOVERNOR_TYPE, 2);
end

function HusmanWaypointArrive(e)
	if ( e.wp == 7 ) then
		eq.signal(GOVERNOR_TYPE, 1);
	end
end

function HusmanTrade(e)
	local item_lib = require("items");
	if ( item_lib.check_turn_in(e.self, e.trade, {item1 = 4327}, 0) ) then
		e.other:QuestReward(e.self, 0, 0, 0, 0, 4393, 5000);
		eq.signal(GOVERNOR_TYPE, 2);
		eq.depop();
	end
	item_lib.return_items(e.self, e.other, e.trade)
end

function GrimlingSpawn(e)
	eq.set_timer("depop", 600000);
end

function event_encounter_load(e)
	eq.register_npc_event("Husman", Event.timer, GOVERNOR_TYPE, TimerEvent);
	eq.register_npc_event("Husman", Event.signal, GOVERNOR_TYPE, SignalEvent);
	eq.register_npc_event("Husman", Event.waypoint_arrive, WALKING_CAT_TYPE, HusmanWaypointArrive);
	eq.register_npc_event("Husman", Event.death, WALKING_CAT_TYPE, HusmanDeath);
	eq.register_npc_event("Husman", Event.death, ROOTED_CAT_TYPE, HusmanDeath);
	eq.register_npc_event("Husman", Event.trade, ROOTED_CAT_TYPE, HusmanTrade);
	for _, typeId in ipairs(GRIMLING_TYPES) do
		eq.register_npc_event("Husman", Event.spawn, typeId, GrimlingSpawn);
	end
end
