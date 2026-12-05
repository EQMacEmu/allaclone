-- Fixture mirroring eastwastes/encounters/ringeight.lua handle MoveTo + pathgrid spawn.

function ArcherWolvenSpawn(e)
	RArcher00 = eq.spawn2(116042,0,0,776,-2953,188,0);
	RWolven00 = eq.spawn2(116043,0,0,800,-2900,180,0);
end

function AmbushSpawn(e)
	eq.spawn2(116029,18,0,-2366,-428,205,0);
	eq.spawn2(116030,19,0,-2364,-448,205,0);
end

function FirstMove(e)
	if(eq.get_entity_list():IsMobSpawnedByEntityID(RArcher00:GetID())) then
		RArcher00:CastToNPC():MoveTo(695,-2455,162,0,true);
	end
	if(eq.get_entity_list():IsMobSpawnedByEntityID(RWolven00:GetID())) then
		RWolven00:CastToNPC():MoveTo(710,-2440,163,0,true);
	end
end

function SecondMove(e)
	RArcher00:CastToNPC():MoveTo(305,-3140,189,128,true);
end

function GaradainWaypoint(e)
	if(e.wp == 9) then
		FirstMove(e);
	elseif(e.wp == 5) then
		SecondMove(e);
	end
end

function event_encounter_load(e)
	eq.register_npc_event("ringeight", Event.waypoint_arrive, 116067, GaradainWaypoint);
	eq.register_npc_event("ringeight", Event.spawn, 116042, ArcherWolvenSpawn);
end
