<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pennsylvania counties publish the parcel's own (postal) site ZIP, which is
 * better than the Census ZCTA we derive. The trigger now derives site_zip
 * from the ZCTA only when the row being written has none. NJ imports never
 * supply one (MOD-IV ZIP fields are the owner's), so NJ is unchanged: the
 * upsert writes site_zip = NULL and the trigger fills it as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION parcels_set_derived() RETURNS trigger AS $$
            BEGIN
                IF NEW.geom IS NULL THEN
                    NEW.centroid := NULL;
                ELSIF TG_OP = 'INSERT'
                   OR NEW.geom IS DISTINCT FROM OLD.geom
                   OR NEW.centroid IS NULL
                   OR NEW.site_zip IS NULL THEN
                    NEW.centroid := ST_Centroid(NEW.geom);
                    IF NEW.site_zip IS NULL THEN
                        NEW.site_zip := (
                            SELECT z.zcta5 FROM zctas z
                            WHERE ST_Covers(z.geom, NEW.centroid)
                            ORDER BY z.zcta5
                            LIMIT 1
                        );
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION parcels_set_derived() RETURNS trigger AS $$
            BEGIN
                IF NEW.geom IS NULL THEN
                    NEW.centroid := NULL;
                    NEW.site_zip := NULL;
                ELSIF TG_OP = 'INSERT'
                   OR NEW.geom IS DISTINCT FROM OLD.geom
                   OR NEW.centroid IS NULL
                   OR NEW.site_zip IS NULL THEN
                    NEW.centroid := ST_Centroid(NEW.geom);
                    NEW.site_zip := (
                        SELECT z.zcta5 FROM zctas z
                        WHERE ST_Covers(z.geom, NEW.centroid)
                        ORDER BY z.zcta5
                        LIMIT 1
                    );
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            SQL);
    }
};
