-- Minimal potimeb Phase1Earth shape for manual overlay + literal boss unlock edge.
local INSTANCE_CONTROLLER_TYPE = 223077;
local RUBBLE_TYPE = 223030;
local ASSASSIN_TYPE = 223031;
local BOSS_TYPE = 223032;

function AssassinDeathComplete(e)
	eq.spawn2(BOSS_TYPE, 0, 0, 71, 1646, 500, 192);
end

function BossDeathComplete(e)
	eq.signal(INSTANCE_CONTROLLER_TYPE, 6, 0, "1;1");
end

function event_encounter_load(e)
	eq.register_npc_event("Phase1Earth", Event.death_complete, ASSASSIN_TYPE, AssassinDeathComplete);
	eq.register_npc_event("Phase1Earth", Event.death_complete, BOSS_TYPE, BossDeathComplete);
end
