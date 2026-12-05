local TRASH_A = 210099;
local TRASH_B = 210419;
local BOSS = 210403;
local SPAWNS = { 346713, 346719, 346722 };

function CountDead(spawns)
	local allDead = true;
	local elist = eq.get_entity_list();
	for _, id in ipairs(spawns) do
		if ( elist:GetSpawnByID(id):GetNPC().valid ) then
			allDead = false;
		end
	end
	return 0, allDead;
end

function ActivateBoss(typeId)
	local npc = eq.get_entity_list():GetNPCByNPCTypeID(typeId);
	if ( npc and npc.valid ) then
		npc:SetBodyType(1, false);
		npc:SetSpecialAbility(24, 0);
	end
end

local killed = 0;
function TrashDeath(e)
	killed = killed + 1;
	if ( killed >= 3 ) then
		local n, allDead = CountDead(SPAWNS);
		if ( allDead ) then
			local spawned = 0;
			while (spawned < 2) do
				eq.spawn2(TRASH_A, 0, 0, 1, 2, 3, 0);
				spawned = spawned + 1;
			end
			ActivateBoss(BOSS);
		end
	end
end

function event_encounter_load(e)
	eq.register_npc_event("ClearCount", Event.death_complete, TRASH_A, TrashDeath);
	eq.register_npc_event("ClearCount", Event.death_complete, TRASH_B, TrashDeath);
end
