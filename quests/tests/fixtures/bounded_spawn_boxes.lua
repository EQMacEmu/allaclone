-- Fixture for bounded random spawn areas (inline and local-var math.random)
local PIT_HATCHLING = 124156
local TRASH_POOL = { 154353, 154354 }

function SpawnInlinePool()
	-- Repeated calls with identical bounds should dedupe to one box
	eq.spawn2(PIT_HATCHLING, 0, 0, math.random(-782, -695), math.random(468, 555), 117, math.random(0, 255))
	eq.spawn2(PIT_HATCHLING, 0, 0, math.random(-782, -695), math.random(468, 555), 117, math.random(0, 255))
	-- ChooseRandom and ARR[math.random(...)]
	eq.spawn2(eq.ChooseRandom(154360, 154361), 0, 0, math.random(-126, -108), math.random(74, 91), 24, 0)
	eq.spawn2(TRASH_POOL[math.random(2)], 0, 0, math.random(10, 50), math.random(-20, -5), 0, 0)
end

function SpawnLocalVars()
	local x = math.random(-1172, -3)
	local y = math.random(4932, 6069)
	eq.spawn2(210469, 0, 0, x, y, -460, 0)
end

function SpawnDualAssign()
	local x, y = math.random(248, 442), math.random(-2412, -2364)
	eq.unique_spawn(210470, 0, 0, x, y, -450, 0)
end

function SpawnRelativeExcluded(e)
	-- Relative offsets around a moving mob must NOT emit bounded spawn boxes
	eq.spawn2(207299, 0, 0, e.self:GetX() + math.random(-30, 30), e.self:GetY() + math.random(-30, 30), e.self:GetZ(), 0)
	local rx = e.self:GetX() + math.random(-20, 20)
	local ry = e.self:GetY() + math.random(-20, 20)
	eq.spawn2(207300, 0, 0, rx, ry, e.self:GetZ(), 0)
end
