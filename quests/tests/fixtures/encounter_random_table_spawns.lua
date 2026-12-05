local TRASH_TYPES = { 154353, 154354, 154355 };
local TRASH2_TYPES = { 210466, 210465 };
local TRIGGER_TYPE = 154091;

function TriggerDeath(e)
	eq.spawn2(eq.ChooseRandom(TRASH2_TYPES[1], TRASH2_TYPES[2]), 0, 0, -232, 717, -368.5, 107);
	eq.spawn2(TRASH_TYPES[math.random(3)], 0, 0, -120, 80, -25, 0);
end

function event_encounter_load(e)
	eq.register_npc_event("RandomPool", Event.death_complete, TRIGGER_TYPE, TriggerDeath);
end
