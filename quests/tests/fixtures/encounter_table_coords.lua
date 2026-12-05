-- Fixture covering:
-- 1) Crazed-style local var coord aliases (mobx = t2[2]; moby = t2[3]) + multi-row dedupe
-- 2) Fennin-style keyed nested [phase][NPC_TYPE] = { {y, x, z, h}, ... } with l[2], l[1], l[3]
-- 3) RingOfFear-style named-field coord record (SPHERE_SPAWN.x/.y/.z)
-- 4) Drornok-style coord-only loop with eq.ChooseRandom NPC targets
-- 5) Xegony-style local namedType = WAVES[roll][1]; local x = WAVES[roll][3]
local TRIGGER_TYPE = 211078
local CRAZED1_TYPE = 211074
local REAVER_TYPE = 217077
local FENNIN_TYPE = 217054
local FAKE_DREAD_TYPE = 48371
local CAVE_TYPES = { 210473, 210474 }
local RINDALER_TYPE = 215416

local TRASH = {
	{
		{ CRAZED1_TYPE, 0, 0, -2484, -1699 },
		{ CRAZED1_TYPE, -2704, -1728, -2383, -1708 },
		{ CRAZED1_TYPE, -2914, -1728, -2573, -1723 },
	},
}

local SPAWNS = {
	[1] = {
		[REAVER_TYPE] = {
			{ -1621, -588, -166.625, 329 },
			{ -1321, -605, -117.375, 37 },
		},
	},
	[4] = {
		[FENNIN_TYPE] = { { -930, -1504, -160, 182 } },
	},
}

local SPHERE_SPAWN = { x = 587, y = 1091, z = -75, h = 128 }

local DRORNOK_ADDS = {
	{ -100, -200, -570 },
	{ -150, -250, -570 },
}

local WAVES = {
	{ RINDALER_TYPE, 215400, -534, 268, 1459.97 },
}

function TriggerDeath(e)
	local mobx, moby
	for room, t1 in ipairs(TRASH) do
		for i, t2 in ipairs(t1) do
			if ( t2[2] == 0 ) then
				mobx = e.self:GetX()
				moby = e.self:GetY()
			else
				mobx = t2[2]
				moby = t2[3]
			end
			eq.spawn2(t2[1], 0, 0, mobx, moby, -112.625, 0)
		end
	end

	for typ, tab in pairs(SPAWNS[1]) do
		for _, l in ipairs(tab) do
			eq.spawn2(typ, 0, 0, l[2], l[1], l[3], l[4]*0.7)
		end
	end

	eq.spawn2(FAKE_DREAD_TYPE, 0, 0, SPHERE_SPAWN.x, SPHERE_SPAWN.y, SPHERE_SPAWN.z + 5, SPHERE_SPAWN.h)

	for _, coords in ipairs(DRORNOK_ADDS) do
		eq.spawn2(eq.ChooseRandom(CAVE_TYPES[1], CAVE_TYPES[2]), 0, 0, coords[1], coords[2], coords[3], 0)
	end

	local roll = math.random(1, 1)
	local namedType = WAVES[roll][1]
	local x = WAVES[roll][3]
	local y = WAVES[roll][4]
	local z = WAVES[roll][5]
	eq.spawn2(namedType, 0, 0, x, y, z, 0)
end

function event_encounter_load(e)
	eq.register_npc_event("TableCoords", Event.death_complete, TRIGGER_TYPE, TriggerDeath)
end
