-- Potime-like signal unlock stub (no death→spawn)
local BOSS_TYPE = 223032;
local GOV_TYPE = 223001;
local ADD_TYPE = 223030;

function BossSignal(e)
	if ( e.signal == 1 ) then
		eq.unique_spawn(ADD_TYPE, 0, 0, 10, 20, 30, 0);
	end
end

function AddDeath(e)
	eq.signal(GOV_TYPE, 1);
end

function event_encounter_load(e)
	eq.register_npc_event("PhaseStub", Event.signal, BOSS_TYPE, BossSignal);
	eq.register_npc_event("PhaseStub", Event.death, ADD_TYPE, AddDeath);
end
