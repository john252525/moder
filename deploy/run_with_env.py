import os,runpy,sys
envfile=sys.argv[1]
target=sys.argv[2]
for line in open(envfile):
    s=line.strip()
    if not s or s[0]=="#" or "=" not in s: continue
    k,v=s.split("=",1)
    os.environ[k]=v
sys.argv=sys.argv[2:]
runpy.run_path(target,run_name="__main__")
