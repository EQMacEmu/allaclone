-- ChooseRandom literal/local-const NPC ids in a death handler → candidate edges.
local WAVE_A = 223020;
local WAVE_B = 223021;
local WAVE_C = 223022;
local PROTECTOR_TYPE = 223028;

function DeathComplete(e)
	eq.spawn2(PROTECTOR_TYPE, 0, 0, 66, 1082, 500, 192);
	eq.spawn2(eq.ChooseRandom(WAVE_A, WAVE_B, WAVE_C), 0, 0, 7, 1089, 495, 0);
	eq.spawn2(eq.ChooseRandom(223024, 223025), 0, 0, 22, 1121, 495, 128);
end

function event_encounter_load(e)
	eq.register_npc_event("UndeadWave", Event.death_complete, 223019, DeathComplete);
end
