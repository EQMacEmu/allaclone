local RHALIQ1_TYPE = 211050;
local RHALIQ2_TYPE = 211106;
local CUSTODIAN_TYPE = 211078;

local VILLAGERS = {
	{ 211093, 638, 1400 },
	{ 211090, 588, 1300 },
};
local ATTACKERS = {
	{ 211105,  930, 1968, 64, 4  },
	{ 211104, 1220, 1906, 128, 14 },
	{ 211103, 1371, 1906, 128, 22 },
};

function Rhaliq2Say(e)
	if ( e.message:findi("hail") ) then
		e.other:Message(0, "Flagged.");
	end
end

function Rhaliq2Spawn(e)
	eq.set_timer("depop", 600000);
end

function Rhaliq2Timer(e)
	eq.depop();
end

function CustodianDeathComplete(e)
	StartEvent();
end

function AttackerDeath(e)
	EventSuccess();
end

function StartEvent()
	for _, t in ipairs(VILLAGERS) do
		eq.spawn2(t[1], 0, 0, t[2], t[3], -106, 64);
	end
	local z;
	for i, t in ipairs(ATTACKERS) do
		z = -106;
		eq.spawn2(t[1], 0, 0, t[2], t[3], z, t[4]);
	end
end

function EventSuccess()
	eq.spawn2(RHALIQ2_TYPE, 0, 0, 456, 1374, -110.4, 65);
end

function event_encounter_load(e)
	eq.register_npc_event("Villagers", Event.say, RHALIQ1_TYPE, Rhaliq2Say);
	eq.register_npc_event("Villagers", Event.say, RHALIQ2_TYPE, Rhaliq2Say);
	eq.register_npc_event("Villagers", Event.spawn, RHALIQ2_TYPE, Rhaliq2Spawn);
	eq.register_npc_event("Villagers", Event.timer, RHALIQ2_TYPE, Rhaliq2Timer);
	eq.register_npc_event("Villagers", Event.death_complete, CUSTODIAN_TYPE, CustodianDeathComplete);
	for _, t in ipairs(ATTACKERS) do
		eq.register_npc_event("Villagers", Event.death_complete, t[1], AttackerDeath);
	end
end
