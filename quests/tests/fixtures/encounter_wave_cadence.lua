-- Husman-shaped wave cadence + size fixture:
--   first wave on a "start" timer, then a "wave" timer with base + math.random(a,b) * k,
--   a GetRandoms(range, math.random(2,5)) spawn count over a 3-point SPAWNS pool,
--   and a ~5% officer swap. A second, constant-driven timer covers local-const resolution.
local GOVERNOR_TYPE = 167608;
local ROOTED_TYPE = 167679;
local OFFICER_TYPE = 167050;
local GRIMLING_A = 167030;
local GRIMLING_B = 167031;
local WAVE_GAP = 120000;

local SPAWNS = {
	{ x = -100, y = 200, z = 5, grid = 1, types = { GRIMLING_A } },
	{ x = -110, y = 210, z = 5, grid = 2, types = { GRIMLING_B } },
	{ x = -120, y = 220, z = 5, grid = 3, types = { GRIMLING_A, GRIMLING_B } },
};

function GetRandoms(range, num)
	local t = {};
	repeat
		table.insert(t, math.random(1, range));
	until #t == num;
	return t;
end

function SpawnWave()
	local spawn, spawnType, officerSpawn;
	local t = GetRandoms(#SPAWNS, math.random(2, 5));
	if ( math.random(100) <= 5 ) then
		officerSpawn = math.random(1, #t);
	end
	for idx, spawnPoint in ipairs(t) do
		spawn = SPAWNS[spawnPoint];
		if ( officerSpawn == idx ) then
			spawnType = OFFICER_TYPE;
		else
			spawnType = spawn.types[math.random(1, #spawn.types)];
		end
		eq.spawn2(spawnType, spawn.grid, 0, spawn.x, spawn.y, spawn.z, 0);
	end
end

function GovernorSignal(e)
	if ( e.signal == 1 ) then
		eq.set_timer("start", 30000);
	end
end

function GovernorTimer(e)
	if ( e.timer == "start" ) then
		eq.stop_timer("start");
		SpawnWave();
		eq.set_timer("wave", 100000 + math.random(1, 10) * 1000);
	elseif ( e.timer == "wave" ) then
		SpawnWave();
	elseif ( e.timer == "reinforce" ) then
		eq.spawn2(GRIMLING_A, 0, 0, 1, 2, 3, 0);
		eq.spawn2(GRIMLING_B, 0, 0, 4, 5, 6, 0);
		eq.set_timer("reinforce", WAVE_GAP);
	end
end

function RootedDeath(e)
	eq.signal(GOVERNOR_TYPE, 2);
end

function event_encounter_load(e)
	eq.register_npc_event("WaveCadence", Event.signal, GOVERNOR_TYPE, GovernorSignal);
	eq.register_npc_event("WaveCadence", Event.timer, GOVERNOR_TYPE, GovernorTimer);
	eq.register_npc_event("WaveCadence", Event.death, ROOTED_TYPE, RootedDeath);
end
