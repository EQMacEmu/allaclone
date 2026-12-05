-- Minimal potimeb Phase6 shape: Quarm → egg unlock note + Egg→Zeb death edge.
local QUARM_TYPE = 223008;
local EGG_TYPE = 223161;
local ZEBUXORUK_TYPE = 223159;
local DRUZZIL_TYPE = 223160;

function QuarmDeathComplete(e)
	eq.signal(223077, 6, 0, "6;1");
end

function EggDeathComplete(e)
	eq.spawn2(ZEBUXORUK_TYPE, 0, 0, e.self:GetX(), e.self:GetY(), e.self:GetZ(), e.self:GetHeading());
end

function event_encounter_load(e)
	eq.register_npc_event("Phase6", Event.death_complete, QUARM_TYPE, QuarmDeathComplete);
	eq.register_npc_event("Phase6", Event.death_complete, EGG_TYPE, EggDeathComplete);
end
