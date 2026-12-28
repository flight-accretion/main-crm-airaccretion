# Sales AI service family: product-by-product approval (2026-12-27)

For the business owner. Each row is one of the 37 production CRM products. **Nothing in the "Needs your approval / decision" rows is active.** The data-driven columns exist in the local development database, but every value is NULL: discovery still uses the product name exactly as before.

How to read the columns:
* **Services**: active / all services of the product in the production export.
* **Family**: for "Recognised" rows, the family the name already gives (active now). For the other rows, the proposed family.
* **Discovery**: whether the AI may offer the product when the customer names only the service and place.
* **Cities**: from valid production service locations. The 5 invalid location links are left out.
* **Routes**: from the production service names. Customer-facing prices never come from here; they come from the website and the approved Meta Catalog.

Families available today: `air_ambulance`, `yacht`, `speed_boat`, `hot_air_balloon`, `pilgrimage`, `private_aircraft_charter`, `private_helicopter_charter`, `plane_joyride`, `helicopter_joyride`. A new family (for example `helicopter_tour`, `helicopter_transfer`, `medical_transfer`, `event_service`) also needs the customer phrases that identify it. That is a small code change, made only after you decide.

| CRM ID | Product | Local | Services | Family | Discovery | Cities | Routes | Status / decision |
|---|---|---|---|---|---|---|---|---|
| 1d68a344 | Air Ambulance | yes | 1/1 | air_ambulance | Yes | — | — | Recognised from name (active now) |
| 81abc6f9 | Cab service | yes | 1/1 | — | Decision | — | — | Add-on: decision (exclude, or offer only with a booking) |
| 7cd932b3 | Call Not Connected | yes | 1/1 | — | No | — | — | Placeholder: proposed exclude (`--exclude`) |
| d4da9f08 | Chardham Yatra by Helicopter | yes | 1/1 | pilgrimage | Yes | Dehradun | — | Recognised from name (active now) |
| ed321d5c | Commercial Plane Ambulance | yes | 1/1 | air_ambulance | After approval | — | — | Needs your approval: Decision: medical transfer on a commercial flight; same urgent handling as air ambulance? |
| 38a03d7d | Daman Plane Ride | yes | 2/2 | plane_joyride | Yes | Diu, Daman | Diu To Daman By Plane; Daman To Diu By Plane | Recognised from name (active now) |
| f15d4a20 | Do Dham Yatra by Helicopter | yes | 2/2 | pilgrimage | After approval | — | — | Needs your approval: Same pilgrimage family as Chardham. |
| 32ca5b01 | Empty | yes | 0/0 | — | No | — | — | Placeholder: proposed exclude (`--exclude`) |
| c53a89cc | Flower Shower | yes | 0/0 | none (new family needed) | No, until decided | — | — | Needs your decision: Decision: event service; new family or offered only when named? |
| c0342204 | Gangtok to Bagdogra / Bagdogra to Gangtok helicopter | yes | 27/27 | private_helicopter_charter | After approval | Gangtok, Bagdogra | Bagdogra To Gangtok By Helicopter; Gangtok To Bagdogra By Helicopter; Gangtok - Bagdogra Cab; Gangtok to Bagdogra By Helicopter; +3 more | Needs your approval: Decision: a scheduled helicopter transfer; charter, or a new helicopter_transfer family? |
| 605fc4bb | Ground Ambulance | yes | 1/1 | none (new family needed) | No, until decided | — | — | Needs your decision: Decision: not an air service; new medical_transfer family or handled by a person only? |
| 3da3b3c0 | Helicopter Charters | yes | 2/2 | private_helicopter_charter | Yes | Mumbai, Pune, Indore | DEHRADUN-NEW TEHRI - ROUND TRIP | Recognised from name (active now) |
| 8838d1d0 | Helicopter Joyride in Pune | yes | 1/2 | helicopter_joyride | Yes | Pune | Shared Helicopter Joyride in Pune | Recognised from name (active now) |
| 565e2e06 | Helicopter Ride in Ahmedabad | yes | 0/0 | helicopter_joyride | Yes | — | — | Recognised from name (active now) |
| d5db76f3 | Helicopter Ride In Mussoorie | yes | 2/2 | helicopter_joyride | Yes | Mussoorie | — | Recognised from name (active now) |
| 1a675091 | Helicopter Tour Bangalore | yes | 4/4 | helicopter_joyride | After approval | Bengaluru, Bangalore Urban | — | Needs your approval: Decision: as for Helicopter Tour Mumbai. |
| 3950a966 | Helicopter Tour Mumbai | yes | 7/7 | helicopter_joyride | After approval | Mumbai | Helicopter Ride In Mumbai - 15 minutes; Helicopter Ride In Mumbai - 30 minutes; Helicopter Ride In Mumbai - 15 minutes each ride; Helicopter Ride In Mumbai - 20 minutes; +1 more | Needs your approval: Decision: the router deliberately treats "helicopter tour" as different from a joyride. Joyride, or a new helicopter_tour family? |
| 3d2546a4 | Hot Air Balloon | yes | 2/2 | hot_air_balloon | Yes | — | — | Recognised from name (active now) |
| 3dd83332 | Hotel | yes | 1/1 | — | Decision | — | — | Add-on: decision (exclude, or offer only with a booking) |
| 39ea36a7 | Incoming Lead | yes | 4/4 | — | No | — | — | Placeholder: proposed exclude (`--exclude`) |
| ca9bbc2e | Late Fee | no | 1/1 | — | No | — | — | Placeholder: proposed exclude (`--exclude`) |
| 5fcc5b4c | Mumbai Shirdi Mumbai | yes | 2/2 | pilgrimage | After approval | Mumbai, Shirdi | — | Needs your approval: Decision: Shirdi darshan by plane; pilgrimage or private_aircraft_charter? |
| b1bc0b81 | Mundra Plane Ride | yes | 6/6 | plane_joyride | Yes | Mundra, Rajkot, Diu, Vadodara | Mundra To Vadodara By Plane; Diu To Mundra By Plane; Mundra To Rajkot By Plane; Rajkot To Mundra By Plane; +2 more | Recognised from name (active now) |
| 1b818c47 | No Requirement | yes | 2/2 | — | No | — | — | Placeholder: proposed exclude (`--exclude`) |
| 8dc1669e | Plane Ride in Aligarh | yes | 0/1 | plane_joyride | Yes | — | — | Recognised from name (active now) |
| 68f10aed | Plane Ride in Mumbai | yes | 6/6 | plane_joyride | Yes | Mumbai | Private Plane Ride In Mumbai -  30 Minutes Each | Recognised from name (active now) |
| 5b93b047 | Private Plane Charters | yes | 2/2 | private_aircraft_charter | Yes | Indore, Delhi, Hyderabad, Jaipur, Agra, Kishangarh, Bhopal, Mysuru, Bengaluru, Thiruvananthapuram | — | Recognised from name (active now) |
| 7edd3c1f | Private Plane Joyride Ahmedabad | yes | 3/3 | plane_joyride | After approval | Ahmedabad, Mundra | Mundra - Ahmedabad plane ride; Ahmedabad - Mundra plane ride; Ahmedabad - Mundra - Ahmedabad plane ride. | Needs your approval: "plane joyride" is not a router keyword today. |
| 1ae84c34 | Private Plane Tour Hyderabad ( Nagarjuna Sagar) | yes | 1/1 | plane_joyride | After approval | Hyderabad | — | Needs your approval: Decision: a sightseeing plane tour; joyride family? |
| 31dcfd2f | Private Plane Tour Surat | yes | 1/1 | plane_joyride | After approval | Surat | — | Needs your approval: Decision: as for Hyderabad. |
| 0b953ef0 | Speed Boat Mumbai | yes | 7/7 | speed_boat | Yes | Mumbai | Speed Boat From Mumbai To Mandwa and return; 5 Seater Speed Boat From Mumbai To Elephanta; 18 Seater Speed Boat From Mumbai To Elephanta; 18 Seater Speed Boat From Mumbai To Alibaug; +3 more | Recognised from name (active now) |
| ffdd68a8 | Train Ambulance | yes | 1/1 | none (new family needed) | No, until decided | — | — | Needs your decision: Decision: as for Ground Ambulance. |
| e484ba7b | Ujjain/Indore/Omkareshwar | yes | 10/10 | pilgrimage | Yes | Indore, Ujjain | Indore to Ujjain Helicopter (One way); Indore -Omkareshwar - Ujjain - Indore (Night Halt); Indore - Ujjain - Indore; Ujjain to Indore Helicopter (One way); +3 more | Recognised from name (active now) |
| fdfe0007 | Vaishnodevi Yatra | yes | 4/5 | pilgrimage | Yes | Jammu, Katra | Vaishnodevi Yatra By Helicopter (Jammu-Bhawan-Jammu) | Recognised from name (active now) |
| d29b037f | Yacht in Chennai | yes | 4/6 | yacht | Yes | Chennai | — | Recognised from name (active now) |
| 55157fba | Yacht in Goa | yes | 66/72 | yacht | Yes | North Goa, Panaji, Goa Velha | Luxury Cruiser-60 Yacht In Goa | Recognised from name (active now) |
| 8a08fdc4 | Yacht in Mumbai | yes | 31/39 | yacht | Yes | Mumbai, Mumbai Suburban | Azimut 38 - Yacht In Mumbai; Alibaug to Mumbai speed boat | Recognised from name (active now) |

## Decisions requested

Counts (reconciled with the local database on 2026-12-27): 37 unique products = 18 recognised from names + 9 proposed + 3 undecided + 2 add-ons + 5 placeholders. 36 are local; Late Fee exists only in the production export (intentionally not imported).

1. **Approve as proposed (9 rows "Needs your approval")?** Commercial Plane Ambulance → `air_ambulance` (it would then also get the urgent handling); Do Dham → `pilgrimage` (it stays a separate product from Chardham); Gangtok–Bagdogra → `private_helicopter_charter` or a new `helicopter_transfer`; Helicopter Tour Mumbai and Bangalore → `helicopter_joyride` or a new `helicopter_tour`; Mumbai Shirdi Mumbai → `pilgrimage` or `private_aircraft_charter`; Private Plane Joyride Ahmedabad and the Hyderabad and Surat plane tours → `plane_joyride`.
2. **No family yet (3 rows)**: Flower Shower, Ground Ambulance and Train Ambulance. Should each get a new family, or be handled only by a person?
3. **Add-ons (2 rows)**: should Cab service and Hotel be excluded from discovery, or offered only alongside a booking?
4. **Placeholders (5 rows)**: the name rules already never offer Call Not Connected, Empty, Incoming Lead, No Requirement and Late Fee (which is not local). Should they also be marked `--exclude` explicitly?

When you decide, each one is applied with `php artisan ai:product-family set --product=<id> --family=<family> --by="<your name>"` (or `--exclude`). Every change records who made it and when.
