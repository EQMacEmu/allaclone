local CONTROLLER = 215423;
local ISLE1 = 215026;
local ISLE2 = 215027;
local ADD = 215397;
local BOSS = 215399;
local AVATAR = 215393;
local ISLAND_SPAWNIDS = { 367294, 366886, 366641 };
local LOCS = {
	{ 1, 2, 3, 4 },
	{ 5, 6, 7, 8 },
};
local TIMER = "repop";

function RepopIsland()
	local elist = eq.get_entity_list();
	for _, id in ipairs(ISLAND_SPAWNIDS) do
		elist:GetSpawnByID(id):Repop();
	end
end

function CheckIsland()
	local elist = eq.get_entity_list();
	for _, id in ipairs(ISLAND_SPAWNIDS) do
		if ( elist:GetSpawnByID(id):GetNPC().valid ) then
			eq.set_timer(TIMER, 1080000);
			return false;
		end
	end
	return true;
end

function ControllerTimer(e)
	if ( e.timer == TIMER ) then
		RepopIsland();
	end
end

function ControllerSignal(e)
	if ( e.signal == 1 ) then
		if ( CheckIsland() ) then
			for i, locs in ipairs(LOCS) do
				eq.spawn2(ADD, 0, 0, locs[1], locs[2], locs[3], locs[4]);
			end
		end
	elseif ( e.signal == 2 ) then
		if ( not eq.get_entity_list():IsMobSpawnedByNpcTypeID(ADD) ) then
			eq.unique_spawn(BOSS, 0, 0, 9, 9, 9, 0);
		end
	end
end

function IsleDeath(e)
	eq.signal(CONTROLLER, 1);
end

function AddDeath(e)
	eq.signal(CONTROLLER, 2);
end

function BossDeath(e)
	eq.unique_spawn(AVATAR, 0, 0, 1, 1, 1, 0);
end

function event_encounter_load(e)
	eq.register_npc_event("ClearIsle", Event.signal, CONTROLLER, ControllerSignal);
	eq.register_npc_event("ClearIsle", Event.timer, CONTROLLER, ControllerTimer);
	eq.register_npc_event("ClearIsle", Event.death, ISLE1, IsleDeath);
	eq.register_npc_event("ClearIsle", Event.death, ISLE2, IsleDeath);
	eq.register_npc_event("ClearIsle", Event.death, ADD, AddDeath);
	eq.register_npc_event("ClearIsle", Event.death_complete, BOSS, BossDeath);
end
