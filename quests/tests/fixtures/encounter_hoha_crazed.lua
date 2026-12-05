local ALEKSON1_TYPE = 211060;
local ALEKSON2_TYPE = 211108;
local CUSTODIAN_TYPE = 211078;
local MIRANDA_TYPE = 211082;
local CRAZED1_TYPE = 211074;
local DRIFTER_TYPE = 211075;
local ADVOCENT_TYPE = 211084;
local HALGOZ_TYPE = 211086;

local TRASH = {
	{
		{ CRAZED1_TYPE, 0, 0, -2484, -1699 },
	},
	{
		{ DRIFTER_TYPE, -2958, -1552, -3141, -1698 },
	},
};

local BOSSES = {
	{ ADVOCENT_TYPE, -2462, -1724, 0, 0 },
	{ HALGOZ_TYPE, -3163, -1734, -3144, -1735 },
};

function CustodianDeathComplete(e)
	StartEvent(e.self:GetX(), e.self:GetY());
end

function AttackerDeath(e)
	local boss = BOSSES[1];
	eq.unique_spawn(boss[1], 0, 0, boss[2], boss[3], -112.625, 0);
end

function BossDeath(e)
	EventSuccess();
end

function StartEvent(x, y)
	eq.spawn2(MIRANDA_TYPE, 0, 0, -3160, -1719, -112.625, 141);
	for room, t1 in ipairs(TRASH) do
		for i, t2 in ipairs(t1) do
			eq.spawn2(t2[1], 0, 0, t2[2], t2[3], -112.625, 0);
		end
	end
end

function EventSuccess()
	eq.spawn2(ALEKSON2_TYPE, 0, 0, -2330, -1724, -110.4, 192);
end

function event_encounter_load(e)
	eq.register_npc_event("Crazed", Event.death_complete, CUSTODIAN_TYPE, CustodianDeathComplete);
	local t = { CRAZED1_TYPE, DRIFTER_TYPE, ADVOCENT_TYPE, HALGOZ_TYPE };
	for i, typeid in ipairs(t) do
		if ( i < 3 ) then
			eq.register_npc_event("Crazed", Event.death, typeid, AttackerDeath);
		else
			eq.register_npc_event("Crazed", Event.death_complete, typeid, BossDeath);
		end
	end
end
